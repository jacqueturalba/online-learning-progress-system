<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { millisecondsToTimestamp, timestampToMilliseconds } from '../utils/subtitleTime';
import { clearSubtitleRecoveryDraft, readSubtitleRecoveryDraft, recoveryMatchesCue, subtitleRecoveryKey, writeSubtitleRecoveryDraft } from '../utils/subtitleDraftRecovery';

type Cue = { id: string; order: number; text: string; start_ms: number | null; end_ms: number | null; original_start_ms: number | null; original_end_ms: number | null; correction_status: string; validation_status: string; revision: number };
const props = defineProps<{ lessonId: number; lessonTitle: string; userId?: number; generationUuid?: string; trackId?: number | null; language?: 'en' | 'fil'; operationId?: number | null }>();
const emit = defineEmits<{ close: []; aggregated: [language: 'en' | 'fil'] }>();
const subtitleLanguage = computed(() => props.language ?? 'en');
const isUploadedSource = computed(() => !!props.trackId);
const recoveryKey = computed(() => subtitleRecoveryKey({ userId: props.userId, lessonId: props.lessonId, trackId: props.trackId, generationUuid: props.generationUuid, language: subtitleLanguage.value, operationId: props.operationId }));
const cues = ref<Cue[]>([]), selectedIndex = ref(0), cueApi = ref<any>(null), loading = ref(true), saving = ref(false), aggregating = ref(false);
const error = ref(''), notice = ref(''), history = ref<any[]>([]), showHistory = ref(false), showVideo = ref(false), videoRequested = ref(false), videoError = ref('');
const recoveryNotice = ref(''), authExpired = ref(false), reauthBusy = ref(false), reauthEmail = ref(''), reauthPassword = ref(''), reauthError = ref(''), staleRecoveryDraft = ref(false), recoveryReady = ref(false);
const startText = ref(''), endText = ref(''), textDraft = ref(''), audio = ref<HTMLAudioElement | null>(null), video = ref<HTMLVideoElement | null>();
const replayStopMs = ref<number | null>(null), dragMarker = ref<'start' | 'end' | null>(null), waveform = ref<HTMLElement | null>(null);
const audioNowMs = ref(0), speed = ref(1), contextMs = ref(1000), zoom = ref(1);
let syncingMedia = false;
const selected = computed(() => cues.value[selectedIndex.value] ?? null);
const durationMs = computed(() => Number(cueApi.value?.audio_duration_ms ?? 0));
const timelineStartMs = computed(() => Number(cueApi.value?.audio_timeline_start_ms ?? 0));
const visibleDurationMs = computed(() => durationMs.value > 0 ? durationMs.value / zoom.value : 0);
const visibleStartMs = computed(() => {
  if (zoom.value <= 1 || !selected.value?.start_ms || durationMs.value <= 0) return timelineStartMs.value;
  const center = (selected.value.start_ms + (selected.value.end_ms ?? selected.value.start_ms)) / 2;
  return Math.max(timelineStartMs.value, Math.min(timelineStartMs.value + durationMs.value - visibleDurationMs.value, center - visibleDurationMs.value / 2));
});
const playheadMs = computed(() => audioNowMs.value + timelineStartMs.value);
const parsedStart = computed(() => timestampToMilliseconds(startText.value));
const parsedEnd = computed(() => timestampToMilliseconds(endText.value));
const isDirty = computed(() => !!selected.value && (parsedStart.value !== selected.value.start_ms || parsedEnd.value !== selected.value.end_ms || (isUploadedSource.value && textDraft.value !== selected.value.text)));
const cueDuration = computed(() => parsedStart.value !== null && parsedEnd.value !== null ? parsedEnd.value - parsedStart.value : null);
const validation = computed(() => {
  const result: Array<{ label: string; state: 'ok' | 'warning' | 'error' }> = [];
  const rules = cueApi.value?.validation_rules || { min_duration_ms: 50, max_duration_ms: 15000, max_line_chars: 42, max_lines: 2, max_reading_cps: 50 };
  const minDuration = Number(rules.min_duration_ms ?? 50), maxDuration = Number(rules.max_duration_ms ?? 15000);
  const maxLines = Number(rules.max_lines ?? 2), maxLineChars = Number(rules.max_line_chars ?? 42);
  const maxReadingCps = Number(rules.max_reading_cps ?? 50);
  result.push({ label: 'Valid start and end values', state: parsedStart.value !== null && parsedEnd.value !== null && parsedStart.value >= 0 && parsedEnd.value > parsedStart.value ? 'ok' : 'error' });
  result.push({ label: 'Within available audio', state: parsedStart.value !== null && parsedEnd.value !== null && parsedStart.value >= timelineStartMs.value && parsedEnd.value <= timelineStartMs.value + durationMs.value ? 'ok' : 'error' });
  const durationLabel = cueDuration.value === null ? 'Duration unavailable' : `Duration ${(cueDuration.value / 1000).toFixed(3)}s (allowed ${(minDuration / 1000).toFixed(3)}–${(maxDuration / 1000).toFixed(3)}s)`;
  result.push({ label: durationLabel, state: cueDuration.value !== null && cueDuration.value >= minDuration && cueDuration.value <= maxDuration ? 'ok' : 'error' });
  const lines = (isUploadedSource.value ? textDraft.value : selected.value?.text || '').split(/\r?\n/);
  result.push({ label: `At most ${maxLines} subtitle lines`, state: selected.value && lines.length <= maxLines ? 'ok' : 'error' });
  result.push({ label: `Each line at most ${maxLineChars} characters`, state: selected.value && lines.every(line => Array.from(line).length <= maxLineChars) ? 'ok' : 'error' });
  if (isUploadedSource.value) result.push({ label: 'Cue text is not empty', state: textDraft.value.trim() ? 'ok' : 'error' });
  if (selected.value && parsedStart.value !== null && parsedEnd.value !== null) {
    const prior = cues.value[selectedIndex.value - 1], next = cues.value[selectedIndex.value + 1];
    result.push({ label: 'No neighboring cue overlaps', state: (!prior || prior.end_ms === null || parsedStart.value >= prior.end_ms) && (!next || next.start_ms === null || parsedEnd.value <= next.start_ms) ? 'ok' : 'error' });
    const cps = Array.from(isUploadedSource.value ? textDraft.value.trim() : selected.value.text.trim()).length / Math.max(0.001, (parsedEnd.value - parsedStart.value) / 1000);
    result.push({ label: `Reading speed at most ${maxReadingCps} ${maxReadingCps === 1 ? 'character' : 'characters'}/second`, state: cps <= maxReadingCps ? 'ok' : 'error' });
  }
  return result;
});
const canSave = computed(() => isDirty.value && !saving.value && validation.value.every(item => item.state !== 'error'));
const progress = computed(() => cues.value.length ? Math.round(cues.value.filter(cue => cue.correction_status === 'corrected').length / cues.value.length * 100) : 0);
const nav = () => props.trackId
  ? `/api/admin/lessons/${props.lessonId}/subtitle-tracks/${props.trackId}`
  : `/api/admin/lessons/${props.lessonId}/subtitle-generations/${props.generationUuid}`;

async function api(url: string, method = 'GET', body?: unknown) {
  const response = await fetch(url, { method, credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content || '' }, body: body === undefined ? undefined : JSON.stringify(body) });
  const data = await response.json().catch(() => ({}));
  if (!response.ok) { const message = data.message || Object.values(data.errors || {}).flat()[0] || `Request failed (${response.status}).`; throw Object.assign(new Error(String(message)), { status: response.status, data }); }
  return data;
}

async function load() {
  loading.value = true; error.value = ''; recoveryReady.value = false;
  try {
    if (isUploadedSource.value) {
      await api(`${nav()}/cues/initialize`, 'POST', {});
      cueApi.value = await api(`${nav()}/cues`);
    } else {
      await api(`${nav()}/cues/initialize`, 'POST', { language: subtitleLanguage.value,
        ...(subtitleLanguage.value === 'fil' ? { operation_id: props.operationId } : {}) });
      cueApi.value = await api(`${nav()}/cues?language=${subtitleLanguage.value}${subtitleLanguage.value === 'fil' ? `&operation_id=${props.operationId}` : ''}`);
    }
    cues.value = cueApi.value.cues || [];
    if (!cues.value.length) throw new Error('No subtitle cues were produced.');
    selectedIndex.value = 0; chooseCue(false);
    const draft = readSubtitleRecoveryDraft(localStorage, recoveryKey.value);
    staleRecoveryDraft.value = false; recoveryNotice.value = '';
    if (draft) {
      const index = cues.value.findIndex(cue => cue.id === draft.cueId);
      if (index >= 0 && recoveryMatchesCue(draft, cues.value[index])) {
        selectedIndex.value = index; chooseCue(false);
        startText.value = draft.startText; endText.value = draft.endText; textDraft.value = draft.textDraft;
        recoveryNotice.value = 'Recovered an unsaved edit from this browser. It is still a draft until the server confirms Save Correction.';
      } else {
        staleRecoveryDraft.value = true;
        recoveryNotice.value = 'A saved recovery draft belongs to an older cue revision. It was not restored over the newer server version.';
      }
    }
  } catch (caught) { error.value = (caught as Error).message; }
  finally { recoveryReady.value = true; loading.value = false; }
}

watch([startText, endText, textDraft, selectedIndex], () => {
  if (!recoveryReady.value || !isDirty.value || !selected.value) return;
  writeSubtitleRecoveryDraft(localStorage, recoveryKey.value, {
    cueId: selected.value.id, revision: selected.value.revision, startText: startText.value, endText: endText.value,
    textDraft: textDraft.value, selectedIndex: selectedIndex.value, savedAt: new Date().toISOString(),
  });
}, { flush: 'sync' });

function clearRecoveryDraft() {
  clearSubtitleRecoveryDraft(localStorage, recoveryKey.value);
  staleRecoveryDraft.value = false; recoveryNotice.value = '';
}

function chooseCue(ask = true) {
  if (ask && isDirty.value && !window.confirm('Discard the unsaved cue timing edit and move to another cue?')) return false;
  const cue = selected.value;
  startText.value = millisecondsToTimestamp(cue?.start_ms);
  endText.value = millisecondsToTimestamp(cue?.end_ms);
  textDraft.value = cue?.text || '';
  replayStopMs.value = null;
  if (cue?.start_ms !== null && cue?.start_ms !== undefined) seekLessonTime(cue.start_ms);
  return true;
}
function moveCue(direction: number) {
  if (!cues.value.length || (direction < 0 && selectedIndex.value === 0) || (direction > 0 && selectedIndex.value >= cues.value.length - 1)) return;
  if (isDirty.value && !window.confirm('Discard the unsaved cue timing edit and move to another cue?')) return;
  if (isDirty.value) clearRecoveryDraft();
  selectedIndex.value += direction; chooseCue(false);
}
function jumpToCue(value: string) {
  const index = Number(value) - 1;
  if (!Number.isInteger(index) || index < 0 || index >= cues.value.length) return;
  if (isDirty.value && !window.confirm('Discard the unsaved cue timing edit and move to another cue?')) return;
  if (isDirty.value) clearRecoveryDraft();
  selectedIndex.value = index; chooseCue(false);
}
function selectCue(index: number) {
  if (index === selectedIndex.value) return;
  if (isDirty.value && !window.confirm('Discard the unsaved cue timing edit and move to another cue?')) return;
  if (isDirty.value) clearRecoveryDraft();
  selectedIndex.value = index; chooseCue(false);
}
function seekLessonTime(absoluteMs: number) {
  if (!audio.value || !Number.isFinite(absoluteMs)) return;
  const target = Math.max(0, Math.min(durationMs.value, absoluteMs - timelineStartMs.value));
  audio.value.currentTime = target / 1000; audioNowMs.value = Math.round(target);
  syncVideoToAudio();
}
function onAudioTime() {
  if (!audio.value) return;
  audioNowMs.value = Math.round(audio.value.currentTime * 1000);
  if (replayStopMs.value !== null && audioNowMs.value + timelineStartMs.value >= replayStopMs.value) { audio.value.pause(); replayStopMs.value = null; }
  syncVideoToAudio();
}
function syncVideoToAudio() {
  if (!showVideo.value || !video.value || !audio.value || syncingMedia) return;
  const lessonPosition = playheadMs.value / 1000;
  if (Math.abs(video.value.currentTime - lessonPosition) > 0.3) {
    syncingMedia = true; video.value.currentTime = lessonPosition; queueMicrotask(() => { syncingMedia = false; });
  }
}
function onVideoSeek() {
  if (syncingMedia || !showVideo.value || !video.value || !audio.value) return;
  syncingMedia = true;
  audio.value.currentTime = Math.max(0, Math.min(durationMs.value, video.value.currentTime * 1000 - timelineStartMs.value)) / 1000;
  audioNowMs.value = Math.round(audio.value.currentTime * 1000);
  queueMicrotask(() => { syncingMedia = false; });
}
function onAudioPlay() {
  window.dispatchEvent(new CustomEvent('subtitle-audio-play', { detail: audio.value }));
  if (showVideo.value && video.value) { video.value.currentTime = playheadMs.value / 1000; video.value.playbackRate = audio.value?.playbackRate || speed.value; void video.value.play().catch(() => {}); }
}
function onOtherSubtitleAudioPlay(event: Event) {
  if ((event as CustomEvent<HTMLAudioElement>).detail !== audio.value) { audio.value?.pause(); video.value?.pause(); }
}
function onAudioPause() { video.value?.pause(); }
function onVideoPlay() {
  if (!audio.value || syncingMedia) return;
  audio.value.currentTime = Math.max(0, Math.min(durationMs.value, (video.value?.currentTime ?? 0) * 1000 - timelineStartMs.value)) / 1000;
  audioNowMs.value = Math.round(audio.value.currentTime * 1000);
  if (audio.value.paused) void audio.value.play().catch(() => { video.value?.pause(); });
}
function onVideoPause() { if (audio.value && !audio.value.paused && !syncingMedia) audio.value.pause(); }
function replayCue(withContext: boolean) {
  if (selected.value?.start_ms === null || selected.value?.start_ms === undefined || selected.value.end_ms === null) return;
  const before = withContext ? contextMs.value : 0;
  const after = withContext ? contextMs.value : 0;
  replayStopMs.value = selected.value.end_ms + after;
  seekLessonTime(Math.max(timelineStartMs.value, selected.value.start_ms - before));
  void audio.value?.play();
}
function parseDraft(side: 'start' | 'end') {
  const value = side === 'start' ? parsedStart.value : parsedEnd.value;
  if (value === null) return;
  updateDraft(side, value);
}
function updateDraft(side: 'start' | 'end', value: number) {
  if (side === 'start') startText.value = millisecondsToTimestamp(value); else endText.value = millisecondsToTimestamp(value);
}
function pointerMs(event: PointerEvent): number {
  const rect = waveform.value?.getBoundingClientRect();
  if (!rect || durationMs.value <= 0) return 0;
  return Math.round(Math.max(0, Math.min(1, (event.clientX - rect.left) / rect.width)) * visibleDurationMs.value) + visibleStartMs.value;
}
function waveformPosition(milliseconds: number | null): string {
  if (milliseconds === null || visibleDurationMs.value <= 0) return '0%';
  return `${Math.max(0, Math.min(100, ((milliseconds - visibleStartMs.value) / visibleDurationMs.value) * 100))}%`;
}
function markerDown(event: PointerEvent, side: 'start' | 'end') {
  event.preventDefault(); dragMarker.value = side; (event.currentTarget as HTMLElement).setPointerCapture(event.pointerId); markerMove(event);
}
function markerMove(event: PointerEvent) {
  if (!dragMarker.value) return;
  const point = pointerMs(event), gap = 20;
  if (dragMarker.value === 'start') updateDraft('start', Math.max(timelineStartMs.value, Math.min(point, (parsedEnd.value ?? point + gap) - gap)));
  else updateDraft('end', Math.min(timelineStartMs.value + durationMs.value, Math.max(point, (parsedStart.value ?? point - gap) + gap)));
}
function seekWave(event: PointerEvent) { if (!dragMarker.value) seekLessonTime(pointerMs(event)); }
function changeSpeed(value: string) { speed.value = Number(value); if (audio.value) audio.value.playbackRate = speed.value; if (video.value) video.value.playbackRate = speed.value; }
function toggleVideo() {
  showVideo.value = !showVideo.value;
  sessionStorage.setItem(`subtitle-video-preview-${props.trackId ?? props.generationUuid}`, showVideo.value ? '1' : '0');
  if (showVideo.value) { videoRequested.value = true; if (video.value && audio.value) { video.value.currentTime = playheadMs.value / 1000; if (!audio.value.paused) void video.value.play().catch(() => {}); } }
  else video.value?.pause();
}
async function save() {
  if (!selected.value || !canSave.value || parsedStart.value === null || parsedEnd.value === null) return;
  saving.value = true; error.value = ''; notice.value = '';
  try {
    const result = await api(`${nav()}/cues/${selected.value.id}/timing`, 'PATCH', {
      ...(isUploadedSource.value ? { text: textDraft.value } : { language: subtitleLanguage.value }),
      start_ms: parsedStart.value, end_ms: parsedEnd.value, expected_revision: selected.value.revision,
    });
    if (isUploadedSource.value) selected.value.text = result.text;
    selected.value.start_ms = result.start_ms; selected.value.end_ms = result.end_ms;
    selected.value.revision = result.revision; selected.value.correction_status = result.correction_status; selected.value.validation_status = result.validation_status;
    clearRecoveryDraft(); authExpired.value = false;
    cueApi.value.status = isUploadedSource.value ? 'needs_timestamp_review' : 'needs_timestamp_review';
    cueApi.value.cues = cues.value; cueApi.value.progress = { ...cueApi.value.progress, corrected: cues.value.filter(cue => cue.correction_status === 'corrected').length };
    chooseCue(false); notice.value = isUploadedSource.value ? 'Cue correction saved with a new revision. Save the edited subtitle after reviewing all cues.' : 'Cue timing saved. Rebuild the complete English SRT after reviewing all cues.';
  } catch (caught) {
    const failure = caught as Error & { status?: number };
    if (failure.status === 401 || failure.status === 419) {
      authExpired.value = true;
      error.value = 'Your sign-in or CSRF session expired. This edit was not saved; a recovery copy is being kept in this browser.';
    } else if (!failure.status) {
      error.value = 'The save could not reach the server. It was not reported as saved; this edit is recoverable in this browser.';
    } else error.value = failure.message; /* Keep draft values after stale revision or validation failure. */
  }
  finally { saving.value = false; }
}
async function resetOriginal() {
  if (!selected.value || selected.value.original_start_ms === null || selected.value.original_end_ms === null) return;
  startText.value = millisecondsToTimestamp(selected.value.original_start_ms);
  endText.value = millisecondsToTimestamp(selected.value.original_end_ms);
  await nextTick();
  await save();
}
async function loadHistory() {
  if (!selected.value) return;
  try { const result = await api(isUploadedSource.value ? `${nav()}/cues/${selected.value.id}/history` : `${nav()}/cues/${selected.value.id}/history?language=${subtitleLanguage.value}`); history.value = result.history || []; showHistory.value = true; }
  catch (caught) { error.value = (caught as Error).message; }
}
async function aggregate() {
  aggregating.value = true; error.value = ''; notice.value = '';
  try {
    const body: Record<string, unknown> = isUploadedSource.value ? {} : { language: subtitleLanguage.value };
    if (!isUploadedSource.value && subtitleLanguage.value === 'fil') body.operation_id = props.operationId;
    await api(`${nav()}/cues/aggregate`, 'POST', body);
    cueApi.value.status = isUploadedSource.value ? 'pending_approval' : 'ready_for_review';
    emit('aggregated', subtitleLanguage.value);
    notice.value = isUploadedSource.value ? 'The edited subtitle is saved as a new private draft. It is ready for approval.' : subtitleLanguage.value === 'en' ? 'The corrected complete lesson SRT is ready for English review.' : 'The independently timed Filipino SRT is ready for Filipino approval.';
  }
  catch (caught) { error.value = (caught as Error).message; }
  finally { aggregating.value = false; }
}
function close() { if (isDirty.value && !window.confirm('Discard unsaved cue timing changes and close the editor?')) return; if (isDirty.value) clearRecoveryDraft(); emit('close'); }
function beforeUnload(event: BeforeUnloadEvent) { if (!isDirty.value) return; event.preventDefault(); event.returnValue = ''; }

async function freshCsrfToken(): Promise<string> {
  const response = await fetch('/login', { credentials: 'same-origin', headers: { Accept: 'text/html' } });
  if (!response.ok) throw new Error('Could not refresh the sign-in form. Check your connection and try again.');
  const page = new DOMParser().parseFromString(await response.text(), 'text/html');
  const token = page.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content;
  if (!token) throw new Error('Could not refresh the security token. Reload the sign-in page and try again.');
  const meta = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]');
  if (meta) meta.content = token;
  return token;
}

async function reauthenticate() {
  if (reauthBusy.value) return;
  reauthBusy.value = true; reauthError.value = '';
  try {
    let token = await freshCsrfToken();
    const logout = await fetch('/logout', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': token } });
    if (!logout.ok && logout.status !== 401 && logout.status !== 419) throw new Error('Could not safely restart your sign-in session. Your edit remains recoverable.');
    token = await freshCsrfToken();
    const response = await fetch('/login', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token }, body: JSON.stringify({ email: reauthEmail.value, password: reauthPassword.value, remember: true }) });
    const data = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(data.message || Object.values(data.errors || {}).flat()[0] as string || 'Sign-in failed. Check the email and password.');
    reauthPassword.value = '';
    await freshCsrfToken();
    authExpired.value = false;
    await load();
  } catch (caught) { reauthError.value = (caught as Error).message; }
  finally { reauthBusy.value = false; }
}

onMounted(() => {
  showVideo.value = sessionStorage.getItem(`subtitle-video-preview-${props.trackId ?? props.generationUuid}`) === '1';
  videoRequested.value = showVideo.value;
  window.addEventListener('beforeunload', beforeUnload);
  window.addEventListener('subtitle-audio-play', onOtherSubtitleAudioPlay);
  void load();
});
onUnmounted(() => { window.removeEventListener('beforeunload', beforeUnload); window.removeEventListener('subtitle-audio-play', onOtherSubtitleAudioPlay); video.value?.pause(); audio.value?.pause(); });
</script>

<template>
  <section class="subtitle-cue-editor" aria-label="Subtitle cue correction editor">
    <header class="cue-editor-header">
      <div><button class="text-link" type="button" @click="close">{{ isUploadedSource ? '← Back to subtitle sources' : '← Back to generation' }}</button><h2>Subtitle Cue Correction Editor</h2><p>{{ lessonTitle }} · <template v-if="isUploadedSource">{{ cueApi?.track?.label }} · {{ cueApi?.track?.filename }} · Uploaded · {{ cueApi?.track?.approval_status === 'approved' ? 'Approved' : 'Pending approval' }}</template><template v-else>Generation {{ generationUuid }} · {{ subtitleLanguage === 'en' ? 'English' : 'Filipino' }}</template></p></div>
      <div class="cue-editor-progress"><strong>Cue {{ cues.length ? selectedIndex + 1 : 0 }} of {{ cues.length }}</strong><progress max="100" :value="progress"></progress><span>{{ progress }}% corrected</span><span class="category-state archived">{{ cueApi?.status === 'ready_for_review' ? `Ready for ${subtitleLanguage === 'en' ? 'English' : 'Filipino'} review` : 'Needs timing review' }}</span></div>
    </header>
    <p class="category-notice">{{ isUploadedSource ? 'Edit cue wording and timing for this uploaded source. Corrections are revisioned, and the original file remains unchanged.' : subtitleLanguage === 'fil' ? 'Filipino cues are segmented independently. Their timing begins unset and must be reviewed against the audio.' : 'The cue text is read-only. Adjust the cue timing using playback, the waveform markers, or millisecond fields.' }}</p>
    <p v-if="error" class="student-error" role="alert">{{ error }}</p><p v-if="notice" class="category-notice" role="status">{{ notice }}</p><p v-if="recoveryNotice" class="category-notice" role="status">{{ recoveryNotice }} <button class="text-link" type="button" @click="clearRecoveryDraft">Discard recovery draft</button></p>
    <section v-if="authExpired" class="category-notice" aria-label="Sign in again to save subtitle edits"><strong>Sign in again to continue saving</strong><p>Your unsaved edit is preserved locally. Signing in will not retry the save; review the restored edit and click Save Correction again.</p><form @submit.prevent="reauthenticate"><label>Email address<input v-model="reauthEmail" autocomplete="username" type="email" required></label><label>Password<input v-model="reauthPassword" autocomplete="current-password" type="password" required></label><p v-if="reauthError" class="student-error" role="alert">{{ reauthError }}</p><button class="primary" type="submit" :disabled="reauthBusy">{{ reauthBusy ? 'Signing in…' : 'Sign in and recover edit' }}</button></form></section>
    <p v-if="loading" class="muted" role="status">Loading cue timing workspace…</p>
    <div v-else-if="cues.length" class="cue-editor-layout">
      <aside class="cue-list-panel"><h3>Subtitle cues</h3><label class="sr-only" for="cue-jump">Go to cue</label><input id="cue-jump" type="number" min="1" :max="cues.length" :value="selectedIndex + 1" @change="jumpToCue(($event.target as HTMLInputElement).value)"><div class="cue-list-scroll"><button v-for="(cue, index) in cues" :key="cue.id" type="button" class="cue-list-item" :class="{ selected: index === selectedIndex }" @click="selectCue(index)"><strong>{{ index + 1 }}</strong><span>{{ millisecondsToTimestamp(cue.start_ms) || 'Needs timing' }} – {{ millisecondsToTimestamp(cue.end_ms) || 'Needs timing' }}: <br><br>{{ cue.text }}</span><span :class="cue.correction_status === 'corrected' ? 'cue-ok' : cue.validation_status !== 'valid' ? 'cue-warning' : 'cue-pending'">{{ cue.correction_status === 'corrected' ? '✓' : cue.validation_status !== 'valid' ? '!' : '○' }}</span></button></div></aside>
      <main class="cue-editor-main">
        <section v-if="showVideo && videoRequested" class="cue-video-panel"><div class="cue-panel-heading"><strong>Video preview (optional)</strong><button class="secondary-button" type="button" @click="toggleVideo">Hide Video</button></div><video v-if="cueApi.video_url" ref="video" v-show="showVideo" :src="cueApi.video_url" preload="none" controls playsinline @seeking="onVideoSeek" @play="onVideoPlay" @pause="onVideoPause" @error="videoError = 'Video preview is unavailable. Audio correction remains available.'"></video><p v-if="!cueApi.video_url" class="muted">No lesson video is available. Audio correction remains available.</p><p v-if="videoError" class="muted">{{ videoError }}</p></section>
        <div class="cue-panel-heading"><strong>Audio waveform & timing</strong><div><button class="secondary-button" type="button" aria-label="Zoom out waveform" :disabled="zoom <= 1" @click="zoom = Math.max(1, zoom / 2)">−</button><span class="cue-zoom-label">{{ Math.round(zoom * 100) }}%</span><button class="secondary-button" type="button" aria-label="Zoom in waveform" :disabled="zoom >= 8" @click="zoom = Math.min(8, zoom * 2)">+</button><button class="secondary-button" type="button" @click="toggleVideo">{{ showVideo ? 'Hide Video' : 'Show Video' }}</button></div></div>
        <div class="cue-audio-panel">
          <audio v-if="!isUploadedSource" ref="audio" :src="cueApi.audio_url || undefined" preload="metadata" controls @timeupdate="onAudioTime" @play="onAudioPlay" @pause="onAudioPause" @loadedmetadata="onAudioTime" @error="error = 'Prepared lesson audio is unavailable. Timing fields remain available.'"></audio>
          <p v-else class="muted">Timing is based on the selected subtitle file. Adjust the cue markers or enter precise timestamps below.</p>
          <p v-if="!cueApi.audio_url" class="muted">Prepared lesson audio is unavailable. Timing fields remain available.</p>
          <div class="cue-audio-toolbar"><span>{{ millisecondsToTimestamp(playheadMs) }} / {{ millisecondsToTimestamp(timelineStartMs + durationMs) }}</span><label>Speed <select :value="speed" @change="changeSpeed(($event.target as HTMLSelectElement).value)"><option value="0.75">0.75×</option><option value="1">1.0×</option><option value="1.25">1.25×</option><option value="1.5">1.5×</option></select></label><label>Context <select v-model.number="contextMs"><option :value="500">0.5s</option><option :value="1000">1s</option><option :value="2000">2s</option></select></label></div>
        </div>
        <div ref="waveform" class="cue-waveform" :style="cueApi.waveform_url ? { backgroundImage: `url(${cueApi.waveform_url})`, backgroundSize: `${zoom * 100}% 100%`, backgroundPosition: `${zoom <= 1 ? 50 : ((visibleStartMs - timelineStartMs) / Math.max(1, durationMs - visibleDurationMs)) * 100}% center` } : {}" role="slider" aria-label="Lesson audio waveform timeline" tabindex="0" @pointerdown="seekWave" @pointermove="markerMove" @pointerup="dragMarker = null" @pointercancel="dragMarker = null">
          <span class="waveform-playhead" :style="{ left: waveformPosition(playheadMs) }"></span>
          <button class="wave-marker start" type="button" aria-label="Adjust cue start marker" :style="{ left: waveformPosition(parsedStart) }" @pointerdown.stop="markerDown($event, 'start')"></button>
          <button class="wave-marker end" type="button" aria-label="Adjust cue end marker" :style="{ left: waveformPosition(parsedEnd) }" @pointerdown.stop="markerDown($event, 'end')"></button>
          <small v-if="!cueApi?.waveform_url">Waveform unavailable · audio player remains available</small>
        </div>
        <div class="cue-controls-row"><button class="secondary-button" :disabled="selectedIndex === 0" @click="moveCue(-1)">← Previous Cue</button><button v-if="!isUploadedSource" class="secondary-button" @click="replayCue(false)">▶ Replay Cue</button><button v-if="!isUploadedSource" class="secondary-button" @click="replayCue(true)">↻ Replay with context</button><button class="secondary-button" :disabled="selectedIndex >= cues.length - 1" @click="moveCue(1)">Next Cue →</button></div>
        <div v-if="selected" class="cue-bottom-grid">
          <section class="cue-panel">
            <h3>Cue timing</h3>
            <label>Start <input v-model="startText" type="text" inputmode="numeric" placeholder="HH:MM:SS.mmm" @change="parseDraft('start')"></label>
            <div class="fine-adjust">
              <button type="button" @click="updateDraft('start', Math.max(timelineStartMs, (parsedStart ?? timelineStartMs) - 50))">−50 ms</button>
              <button type="button" @click="updateDraft('start', Math.max(timelineStartMs, (parsedStart ?? timelineStartMs) - 10))">−10 ms</button>
              <button type="button" @click="updateDraft('start', (parsedStart ?? timelineStartMs) + 10)">+10 ms</button>
            </div>
            <label>End <input v-model="endText" type="text" inputmode="numeric" placeholder="HH:MM:SS.mmm" @change="parseDraft('end')"></label>
            <div class="fine-adjust">
              <button type="button" @click="updateDraft('end', Math.max((parsedStart ?? 0) + 1, (parsedEnd ?? 0) - 50))">−50 ms</button>
              <button type="button" @click="updateDraft('end', Math.max((parsedStart ?? 0) + 1, (parsedEnd ?? 0) - 10))">−10 ms</button>
              <button type="button" @click="updateDraft('end', (parsedEnd ?? 0) + 10)">+10 ms</button>
            </div>
            <p>Duration: {{ cueDuration === null ? '—' : `${(cueDuration / 1000).toFixed(3)} seconds` }}</p>
            <label v-if="isUploadedSource">Subtitle text <textarea v-model="textDraft" rows="4" maxlength="10000" aria-label="Subtitle cue text"></textarea></label>
            <p v-else class="cue-readonly-text">{{ selected.text }}</p>
            <button class="secondary-button" :disabled="selected.original_start_ms === null || selected.original_end_ms === null || !isDirty" @click="resetOriginal">Reset to original timing and save</button>
          </section>
          <section class="cue-panel"><h3>Validation status</h3><ul class="cue-validation-list"><li v-for="item in validation" :key="item.label" :class="item.state">{{ item.state === 'ok' ? '✓' : item.state === 'warning' ? '!' : '×' }} {{ item.label }}</li></ul><button class="text-link" type="button" @click="loadHistory">Correction history · revision {{ selected.revision }}</button><div v-if="showHistory" class="cue-history"><button type="button" class="text-link" @click="showHistory = false">Hide history</button><p v-for="entry in history" :key="entry.revision">r{{ entry.revision }} · {{ millisecondsToTimestamp(entry.start_ms) }}–{{ millisecondsToTimestamp(entry.end_ms) }} · {{ entry.administrator || 'Admin' }} · {{ entry.corrected_at }}<template v-if="isUploadedSource"><br><small>{{ entry.previous_text }} → {{ entry.text }}</small></template></p></div></section>
          <section class="cue-panel cue-preview-panel"><h3>Subtitle preview</h3><div class="cue-preview">{{ isUploadedSource ? textDraft : selected.text }}</div><small>(2 lines maximum)</small></section>
        </div>
        <footer class="cue-editor-footer"><button class="secondary-button" @click="moveCue(-1)" :disabled="selectedIndex === 0">Previous Cue</button><button class="secondary-button" @click="moveCue(1)" :disabled="selectedIndex >= cues.length - 1">Next Cue</button><button class="success-button" :disabled="!canSave" @click="save">{{ saving ? 'Saving…' : 'Save Correction' }}</button><button class="primary" :disabled="aggregating || isDirty" @click="aggregate">{{ aggregating ? 'Saving subtitle…' : isUploadedSource ? 'Save Edited Subtitle' : 'Build ' + (subtitleLanguage === 'en' ? 'English' : 'Filipino') + ' SRT' }}</button></footer>
      </main>
    </div>
  </section>
</template>
