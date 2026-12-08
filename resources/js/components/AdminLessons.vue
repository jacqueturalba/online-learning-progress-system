<script setup lang="ts">
import { nextTick, onMounted, onUnmounted, reactive, ref } from 'vue';
import { subtitleWorkflowPollingState } from '../utils/subtitlePolling';
import { reconcileServerDraft } from '../utils/subtitleDrafts';
import { parseSubtitleSrt, renderSubtitleSrt, subtitleSections, type SubtitleCue, type SubtitleSection } from '../utils/subtitleEditor';
import AdminLessonMilestone from './AdminLessonMilestone.vue';
import SubtitleCueEditor from './SubtitleCueEditor.vue';

type Category = { id: number; name: string; deleted_at: string | null };
type Lesson = { id: number; category_id: number; title: string; description: string | null; video_stream_url: string | null; thumbnail_url: string | null; duration_seconds: number | null; required_watch_percentage: number; sort_order: number; is_published: boolean; deleted_at: string | null; progress_count: number; category?: Category };
type SubtitleVersion = { operation_id?: number | null; generation_uuid?: string | null; language: 'en' | 'fil'; version_id: string; approved_at: string | null; is_current: boolean; download_url: string };
type ManagedSubtitleTrack = { id: number; language: string; label: string; filename: string; format: string; source_type: string; approval_status: string; uploaded_at: string; student_enabled: boolean; is_default: boolean };
type SubtitleWorkflow = { processing_method?: string; generation?: { uuid: string; status: string; processing_method: string; expected_chunk_count: number; registered_chunk_count: number; succeeded_chunk_count: number; failed_chunk_count: number; error_code?: string | null; error_message?: string | null; approved_version_uuid?: string | null; filipino_version_uuid?: string | null } | null; preparations: any[]; transcripts: any[]; alignments: any[]; translations: any[] };
type TimestampIssue = { chunk_id: number; chunk_index: number; word_position: number; source_word_index: number; text: string; problem_code: string; problem: string; corrected: boolean; resolved?: boolean; correction_revision?: number | null; current_start?: unknown; current_end?: unknown; effective_start?: unknown; effective_end?: unknown; context: Array<{ position: number; text: string }> };
const MAX_VIDEO_SIZE_BYTES = 1000 * 1024 * 1024;
const { userId } = defineProps<{ userId: number }>();
const processingMethodLabel = (method: string) => ({
  whisperx_standard: 'WhisperX standard',
  whisperx_bounded: 'WhisperX bounded windows',
  openai_whisper1: 'OpenAI Whisper-1 transcription & word timestamps',
} as Record<string, string>)[method] || method;
const csrf = () => document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content || '';
const lessons = ref<Lesson[]>([]), categories = ref<Category[]>([]), total = ref(0), loading = ref(false), saving = ref(false), uploading = ref(false), uploadPercent = ref<number | null>(null), error = ref(''), notice = ref('');
const search = ref(''), categoryId = ref(''), status = ref('all'), page = ref(1), lastPage = ref(1), perPage = ref(25), editing = ref<number | null>(null);
const uploadInputKey = ref(0);
const subtitleLessonId = ref(''), subtitleVersions = ref<SubtitleVersion[]>([]), subtitleFiles = reactive<Record<number, File | null>>({});
const subtitleLesson = ref<Lesson | null>(null), subtitleWorkflow = ref<SubtitleWorkflow | null>(null), workflowBusy = ref(false), workflowError = ref('');
const uploadedTracks = ref<ManagedSubtitleTrack[]>([]), uploadLanguage = ref('en'), uploadLabel = ref('English'), uploadFile = ref<File | null>(null), uploadedCueEditorTrackId = ref<number | null>(null);
const isCombinedWhisper1 = () => subtitleWorkflow.value?.processing_method === 'openai_whisper1';
const workflowNotice = ref('');
const workflowWarning = ref('');
const workflowLoading = ref(false);
const transcriptAudio = ref<HTMLAudioElement | null>(null), transcriptAudioUrl = ref(''), transcriptAudioLoading = ref(false), transcriptAudioError = ref('');
let pendingTranscriptAudioSeek: number | null = null;
const transcriptDrafts = reactive<Record<number, string>>({}), translationDrafts = reactive<Record<number, string>>({}), alignmentSrtDrafts = reactive<Record<number, string>>({});
const transcriptServerValues = reactive<Record<number, string>>({}), translationServerValues = reactive<Record<number, string>>({});
const translationCueDrafts = reactive<Record<number, SubtitleCue[]>>({}), translationCueServerValues = reactive<Record<number, string>>({});
const alignmentCueDrafts = reactive<Record<number, SubtitleCue[]>>({}), alignmentCueServerValues = reactive<Record<number, string>>({});
const alignmentSectionIndexes = reactive<Record<number, number>>({}), translationSectionIndexes = reactive<Record<number, number>>({});
const alignmentVisitedSections = reactive<Record<number, number[]>>({}), translationVisitedSections = reactive<Record<number, number[]>>({});
const englishSourceCues = reactive<Record<number, SubtitleCue[] | null>>({});
const generationEnglishSrt = ref(''), generationEnglishSrtServer = ref(''), generationEnglishSrtUuid = ref('');
const subtitleDraftSaving = reactive<Record<string, boolean>>({});
const timestampIssues = ref<TimestampIssue[]>([]), timestampIssueIndex = ref(0), timestampReviewUuid = ref('');
const timestampDraft = reactive({ start: '', end: '' });
const cueEditorGeneration = ref('');
const filipinoCueEditorOperation = ref<number | null>(null);
const filipinoReviewOperation = ref<number | null>(null);
const englishSourceLoads = new Set<number>();
let subtitlePoll: ReturnType<typeof setTimeout> | null = null;
let subtitlePollFailures = 0;
const SUBTITLE_POLL_INTERVAL_MS = 10_000;
const thumbnailFile = ref<File | null>(null), thumbnailPreview = ref<string | null>(null), removeThumbnail = ref(false);
const form = reactive({ category_id: '', title: '', video: null as File | null, description: '', duration_seconds: '', required_watch_percentage: '50', sort_order: '', is_published: false });
async function request(url: string, method = 'GET', body?: unknown) {
  const isForm = body instanceof FormData;
  const headers: Record<string, string> = { Accept: 'application/json', 'X-CSRF-TOKEN': csrf() };
  if (body !== undefined && !isForm) headers['Content-Type'] = 'application/json';
  const response = await fetch(url, { method, credentials: 'same-origin', headers, body: body === undefined ? undefined : isForm ? body : JSON.stringify(body) });
  const data = await response.json().catch(() => ({}));
  if (!response.ok) throw new Error(data.message || Object.values(data.errors || {}).flat()[0] as string || 'Request failed.');
  return data;
}
function uploadRequest(url: string, body: FormData) {
  return new Promise((resolve, reject) => {
    const xhr = new XMLHttpRequest();
    xhr.open('POST', url);
    xhr.withCredentials = true;
    xhr.setRequestHeader('Accept', 'application/json');
    xhr.setRequestHeader('X-CSRF-TOKEN', csrf());
    xhr.upload.addEventListener('progress', event => {
      if (event.lengthComputable) uploadPercent.value = Math.min(100, Math.round(event.loaded / event.total * 100));
    });
    xhr.addEventListener('load', () => {
      const contentType = xhr.getResponseHeader('Content-Type') || '';
      let data: Record<string, any> = {};
      if (contentType.toLowerCase().includes('application/json')) {
        try {
          const parsed = JSON.parse(xhr.responseText || '{}');
          if (parsed && typeof parsed === 'object') data = parsed;
        } catch {
          // A broken JSON response is still handled as a generic server error below.
        }
      }
      if (xhr.status >= 200 && xhr.status < 300) resolve(data);
      else if (xhr.status === 413) {
        reject(new Error('The server rejected this request because its request-body limit is below the upload size. Check the web server, proxy/CDN, and PHP post_max_size limits.'));
      } else {
        const videoErrors = data.errors?.video as string[] | undefined;
        let message = Object.values(data.errors || {}).flat()[0] as string | undefined;
        if (videoErrors?.some(item => /mimes|extension|video type|file type|file of type/i.test(item))) message = 'Unsupported video type. Choose an MP4, MOV, WebM, M4V, or AVI file.';
        else if (videoErrors?.some(item => /max|1024000|kilobytes|1000 MB|server limit/i.test(item))) message = 'The video is too large. Choose a file no larger than 1000 MB.';
        reject(new Error(message || data.message || 'The lesson could not be saved. The server returned an unexpected response.'));
      }
    });
    xhr.addEventListener('error', () => reject(new Error('The upload failed because of a network error. Your form entries are still here.')));
    xhr.addEventListener('abort', () => reject(new Error('The upload was canceled. Your form entries are still here.')));
    xhr.send(body);
  });
}
function chooseVideo(event: Event) {
  const input = event.target as HTMLInputElement;
  const file = input.files?.[0];
  if (!file) return;
  error.value = '';
  const extension = file.name.split('.').pop()?.toLowerCase();
  if (!['mp4', 'mov', 'webm', 'm4v', 'avi'].includes(extension || '')) {
    error.value = 'Unsupported video type. Choose an MP4, MOV, WebM, M4V, or AVI file.';
    input.value = '';
    return;
  }
  if (file.size > MAX_VIDEO_SIZE_BYTES) {
    error.value = 'The video is too large. Choose a file no larger than 1000 MB.';
    input.value = '';
    return;
  }
  form.video = file;
}
async function load() {
  loading.value = true; error.value = '';
  try {
    const query = new URLSearchParams({ page: String(page.value), per_page: String(perPage.value), status: status.value });
    if (search.value.trim()) query.set('search', search.value.trim());
    if (categoryId.value) query.set('category_id', categoryId.value);
    const result = await request(`/api/admin/lessons?${query}`);
    lessons.value = result.lessons.data; total.value = result.lessons.total; lastPage.value = result.lessons.last_page; page.value = result.lessons.current_page; perPage.value = result.lessons.per_page || perPage.value;
    categories.value = result.categories;
    if (!form.category_id) form.category_id = categories.value.find(category => !category.deleted_at)?.id.toString() || '';
  } catch (caught) { error.value = (caught as Error).message; }
  finally { loading.value = false; }
}
function resetForm() { editing.value = null; uploadInputKey.value++; Object.assign(form, { category_id: categories.value.find(c => !c.deleted_at)?.id.toString() || '', title: '', video: null, description: '', duration_seconds: '', required_watch_percentage: '50', sort_order: '', is_published: false }); thumbnailFile.value = null; thumbnailPreview.value = null; removeThumbnail.value = false; }
function edit(lesson: Lesson) { editing.value = lesson.id; uploadInputKey.value++; Object.assign(form, { category_id: String(lesson.category_id), title: lesson.title, video: null, description: lesson.description || '', duration_seconds: lesson.duration_seconds ? String(lesson.duration_seconds) : '', required_watch_percentage: String(lesson.required_watch_percentage ?? 50), sort_order: String(lesson.sort_order), is_published: lesson.is_published }); thumbnailFile.value = null; thumbnailPreview.value = lesson.thumbnail_url; removeThumbnail.value = false; error.value = ''; notice.value = ''; }
function chooseThumbnail(event: Event) { const file = (event.target as HTMLInputElement).files?.[0] ?? null; if (!file) return; if (!['image/jpeg','image/png','image/webp'].includes(file.type) || file.size > 5 * 1024 * 1024) { error.value = 'Choose a JPG, PNG, or WebP image no larger than 5 MB.'; return; } thumbnailFile.value = file; removeThumbnail.value = false; if (thumbnailPreview.value?.startsWith('blob:')) URL.revokeObjectURL(thumbnailPreview.value); thumbnailPreview.value = URL.createObjectURL(file); }
function clearThumbnail() { if (thumbnailPreview.value?.startsWith('blob:')) URL.revokeObjectURL(thumbnailPreview.value); thumbnailFile.value = null; thumbnailPreview.value = null; removeThumbnail.value = true; }
async function save() {
  if (saving.value || uploading.value) return;
  saving.value = true; error.value = ''; notice.value = '';
  const payload = new FormData();
  payload.append('_method', editing.value ? 'PUT' : 'POST');
  const threshold = Number(form.required_watch_percentage);
  if (!Number.isInteger(threshold) || threshold < 1 || threshold > 100) { error.value = 'Required watch percentage must be between 1% and 100%.'; saving.value = false; return; }
  payload.append('category_id', form.category_id); payload.append('title', form.title); payload.append('description', form.description); payload.append('duration_seconds', form.duration_seconds); payload.append('required_watch_percentage', String(threshold)); payload.append('is_published', form.is_published ? '1' : '0');
  if (form.sort_order) payload.append('sort_order', form.sort_order);
  if (form.video) payload.append('video', form.video);
  if (thumbnailFile.value) payload.append('thumbnail', thumbnailFile.value); if (removeThumbnail.value) payload.append('remove_thumbnail', '1');
  try {
    uploading.value = Boolean(form.video); uploadPercent.value = form.video ? 0 : null;
    if (editing.value) await uploadRequest(`/api/admin/lessons/${editing.value}`, payload);
    else await uploadRequest('/api/admin/lessons', payload);
    notice.value = editing.value ? 'Lesson updated.' : 'Lesson added.'; resetForm(); await load();
  } catch (caught) { error.value = (caught as Error).message; }
  finally { saving.value = false; uploading.value = false; uploadPercent.value = null; }
}
async function archive(lesson: Lesson) { error.value = ''; try { await request(`/api/admin/lessons/${lesson.id}`, 'DELETE'); notice.value = 'Lesson archived. Progress is preserved.'; await load(); } catch (caught) { error.value = (caught as Error).message; } }
async function restore(lesson: Lesson) { error.value = ''; try { await request(`/api/admin/lessons/${lesson.id}/restore`, 'POST'); notice.value = 'Lesson restored.'; await load(); } catch (caught) { error.value = (caught as Error).message; } }
async function move(lesson: Lesson, direction: 'up' | 'down') { error.value = ''; try { await request(`/api/admin/lessons/${lesson.id}/move`, 'PATCH', { direction }); await load(); } catch (caught) { error.value = (caught as Error).message; } }
function onFilter() { page.value = 1; void load(); }
function chooseSubtitleFile(operationId: number, event: Event) { subtitleFiles[operationId] = (event.target as HTMLInputElement).files?.[0] || null; }
function markVisited(visited: Record<number, number[]>, id: number, key: number) {
  const keys = visited[id] ?? (visited[id] = []);
  if (!keys.includes(key)) keys.push(key);
}
function alignmentSections(id: number): SubtitleSection[] { return subtitleSections(alignmentCueDrafts[id] ?? []); }
function translationSections(id: number): SubtitleSection[] { return subtitleSections(translationCueDrafts[id] ?? []); }
function initializeEditorSection(id: number, sections: SubtitleSection[], indexes: Record<number, number>, visited: Record<number, number[]>) {
  if (!sections.length) return;
  const current = Math.min(indexes[id] ?? 0, sections.length - 1);
  indexes[id] = current;
  markVisited(visited, id, sections[current].key);
}
function currentSection(sections: SubtitleSection[], indexes: Record<number, number>, id: number) { return sections[indexes[id] ?? 0] ?? null; }
function navigateSection(id: number, sections: SubtitleSection[], indexes: Record<number, number>, visited: Record<number, number[]>, event: Event | number) {
  const requested = typeof event === 'number' ? event : Number((event.target as HTMLSelectElement).value);
  const index = Math.max(0, Math.min(sections.length - 1, requested));
  indexes[id] = index;
  if (sections[index]) markVisited(visited, id, sections[index].key);
}
function sectionProgress(sections: SubtitleSection[], visited: Record<number, number[]>, id: number) {
  const reviewed = visited[id]?.filter(key => sections.some(section => section.key === key)).length ?? 0;
  return { reviewed, total: sections.length, percent: sections.length ? Math.round(reviewed / sections.length * 100) : 0 };
}
function translationCuePosition(id: number, cueIndex: number) { return (translationCueDrafts[id] ?? []).findIndex(cue => cue.index === cueIndex); }
function updateTranslationCue(id: number, cueIndex: number, event: Event) {
  const cue = translationCueDrafts[id]?.find(item => item.index === cueIndex);
  if (cue) cue.text = (event.target as HTMLTextAreaElement).value;
}
function sourceEnglishText(translationId: number, cueIndex: number) {
  const cues = englishSourceCues[translationId];
  return cues?.find(cue => cue.index === cueIndex)?.text ?? (cues === null ? 'The exact approved English source could not be loaded.' : 'Loading the exact approved English source…');
}
async function loadEnglishSourceCues(translation: any) {
  const id = Number(translation.operation_id);
  if (englishSourceLoads.has(id) || englishSourceCues[id] !== undefined) return;
  if (translation.generation_uuid && Array.isArray(translation.source_english_cues)) {
    englishSourceCues[id] = structuredClone(translation.source_english_cues);
    return;
  }
  englishSourceLoads.add(id);
  try {
    const version = subtitleVersions.value.find(item => item.operation_id === Number(translation.source_alignment_operation_id)
      && item.language === 'en' && item.version_id === translation.source_english_srt_version_id);
    if (!version) throw new Error('The approved English version is not listed.');
    const response = await fetch(version.download_url, { credentials: 'same-origin', headers: { Accept: 'application/x-subrip' } });
    if (!response.ok) throw new Error('The approved English subtitle could not be loaded.');
    englishSourceCues[id] = parseSubtitleSrt(await response.text());
  } catch {
    englishSourceCues[id] = null;
  } finally {
    englishSourceLoads.delete(id);
  }
}
function isAlignmentDraftDirty(id: number) { return alignmentCueDrafts[id] ? renderSubtitleSrt(alignmentCueDrafts[id]) !== alignmentCueServerValues[id] : alignmentSrtDrafts[id] !== alignmentCueServerValues[id]; }
function isTranslationDraftDirty(id: number) { return translationCueDrafts[id] ? JSON.stringify(translationCueDrafts[id]) !== translationCueServerValues[id] : translationDrafts[id] !== translationServerValues[id]; }
function isTimestampDraftDirty() {
  const issue = timestampIssues.value[timestampIssueIndex.value];
  if (!issue) return false;
  if (!issue.corrected) return timestampDraft.start !== '' || timestampDraft.end !== '';
  return timestampDraft.start !== String(issue.effective_start ?? '') || timestampDraft.end !== String(issue.effective_end ?? '');
}
function hasUnsavedSubtitleEdits() {
  return Object.keys(transcriptDrafts).some(key => transcriptDrafts[Number(key)] !== transcriptServerValues[Number(key)])
    || Object.keys(alignmentSrtDrafts).some(key => isAlignmentDraftDirty(Number(key)))
    || Object.keys(translationDrafts).some(key => isTranslationDraftDirty(Number(key)))
    || Boolean(generationEnglishSrtUuid.value && generationEnglishSrt.value !== generationEnglishSrtServer.value)
    || isTimestampDraftDirty();
}
function warnBeforeUnload(event: BeforeUnloadEvent) {
  if (!hasUnsavedSubtitleEdits()) return;
  event.preventDefault();
  event.returnValue = '';
}
function confirmCloseSubtitleWorkspace() {
  if (hasUnsavedSubtitleEdits() && !window.confirm('You have unsaved subtitle edits. Leave this workspace and discard those edits?')) return;
  closeSubtitleWorkspace(true);
}
type SubtitleChunk = { operation_id?: number | null; status?: string; error_code?: string | null; error_message?: string | null };
function preparationHasFailedChunk(preparation: { chunks?: SubtitleChunk[] }) {
  return (preparation.chunks ?? []).some(chunk => chunk.status === 'failed');
}
function failedTranscriptionChunks(preparation: { chunks?: SubtitleChunk[] }) {
  return (preparation.chunks ?? []).filter(chunk => chunk.status === 'failed');
}
function stopSubtitlePolling() {
  if (subtitlePoll) clearTimeout(subtitlePoll);
  subtitlePoll = null;
}
function selectTranscriptAudio(transcript: any) {
  if (!transcript.audio?.url) {
    transcriptAudioError.value = 'Prepared full-length audio is unavailable for this transcript.';
    return;
  }
  pendingTranscriptAudioSeek = Math.max(0, Number(transcript.offset_seconds || 0) - Number(transcript.audio.timeline_start_seconds || 0));
  transcriptAudioError.value = '';
  if (transcriptAudioUrl.value !== transcript.audio.url) {
    transcriptAudioLoading.value = true;
    transcriptAudioUrl.value = transcript.audio.url;
    void nextTick(() => { transcriptAudio.value?.load(); void playTranscriptAudioWhenReady(); });
    return;
  }
  seekTranscriptAudio();
  void playTranscriptAudioWhenReady();
}
async function playTranscriptAudioWhenReady() {
  const player = transcriptAudio.value;
  if (!player) return;
  if (player.readyState < 1) await new Promise<void>(resolve => {
    const finish = () => { player.removeEventListener('loadedmetadata', finish); player.removeEventListener('error', finish); resolve(); };
    player.addEventListener('loadedmetadata', finish, { once: true }); player.addEventListener('error', finish, { once: true });
  });
  if (player.readyState < 1) return;
  seekTranscriptAudio();
  try { await player.play(); } catch { transcriptAudioError.value = 'Audio playback could not start. Use the player controls to try again.'; }
}
function onOtherSubtitleAudioPlay(event: Event) {
  if ((event as CustomEvent<HTMLAudioElement>).detail !== transcriptAudio.value) transcriptAudio.value?.pause();
}
function onTranscriptAudioPlay() { window.dispatchEvent(new CustomEvent('subtitle-audio-play', { detail: transcriptAudio.value })); }
function seekTranscriptAudio() {
  const player = transcriptAudio.value;
  if (!player || pendingTranscriptAudioSeek === null || player.readyState < 1) return;
  player.currentTime = Math.min(pendingTranscriptAudioSeek, Number.isFinite(player.duration) ? player.duration : pendingTranscriptAudioSeek);
  pendingTranscriptAudioSeek = null;
  transcriptAudioLoading.value = false;
}
function skipTranscriptAudio(seconds: number) {
  const player = transcriptAudio.value;
  if (player && player.readyState >= 1) player.currentTime = Math.max(0, Math.min(player.duration || Infinity, player.currentTime + seconds));
}
function formatAudioTime(value: number) {
  const seconds = Math.max(0, Math.floor(Number.isFinite(value) ? value : 0));
  return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
}
function scheduleSubtitlePolling(workflow: SubtitleWorkflow | null) {
  stopSubtitlePolling();
  if (!workflow || !subtitleLessonId.value) return;
  const pollingState = subtitleWorkflowPollingState(workflow);
  workflowWarning.value = pollingState.warning || '';
  if (!pollingState.shouldPoll) return;
  subtitlePoll = setTimeout(() => void refreshSubtitleWorkspace(false), SUBTITLE_POLL_INTERVAL_MS);
}
async function refreshSubtitleWorkspace(manual = true) {
  if (!subtitleLessonId.value || workflowLoading.value) return;
  if (manual) subtitlePollFailures = 0;
  workflowLoading.value = true; workflowError.value = '';
  try {
    const [workflow, subtitles, uploaded] = await Promise.all([
      request(`/api/admin/lessons/${subtitleLessonId.value}/subtitle-workflow`),
      request(`/api/admin/lessons/${subtitleLessonId.value}/subtitles`),
      request(`/api/admin/lessons/${subtitleLessonId.value}/subtitle-tracks`),
    ]);
    subtitleWorkflow.value = workflow;
    subtitleVersions.value = subtitles.subtitles || [];
    uploadedTracks.value = uploaded.tracks || [];
    if (timestampReviewUuid.value && (workflow.generation?.uuid !== timestampReviewUuid.value
      || !['needs_timestamp_review', 'ready_for_review'].includes(workflow.generation?.status || ''))) {
      timestampReviewUuid.value = ''; timestampIssues.value = []; timestampDraft.start = ''; timestampDraft.end = '';
    }
    if (generationEnglishSrtUuid.value && (workflow.generation?.uuid !== generationEnglishSrtUuid.value || workflow.generation?.status !== 'ready_for_review')) {
      generationEnglishSrt.value = ''; generationEnglishSrtServer.value = ''; generationEnglishSrtUuid.value = '';
    }
    for (const transcript of workflow.transcripts || []) {
      reconcileServerDraft(transcriptDrafts, transcriptServerValues, transcript.operation_id, transcript.text || '');
    }
    for (const translation of workflow.translations || []) {
      reconcileServerDraft(translationDrafts, translationServerValues, translation.operation_id, translation.text || '');
      if (Array.isArray(translation.cues) && translation.cues.length) {
        const server = JSON.stringify(translation.cues);
        if (translationCueDrafts[translation.operation_id] === undefined || translationCueServerValues[translation.operation_id] === JSON.stringify(translationCueDrafts[translation.operation_id])) {
          translationCueDrafts[translation.operation_id] = structuredClone(translation.cues);
        }
        translationCueServerValues[translation.operation_id] = server;
        initializeEditorSection(translation.operation_id, translationSections(translation.operation_id), translationSectionIndexes, translationVisitedSections);
      }
      void loadEnglishSourceCues(translation);
    }
    for (const alignment of workflow.alignments || []) {
      if ((alignment.status === 'succeeded' || alignment.review_available) && alignmentSrtDrafts[alignment.operation_id] === undefined) {
        try {
          const preview = await request(`/api/admin/whisperx-alignments/${alignment.operation_id}/preview`);
          alignmentSrtDrafts[alignment.operation_id] = preview.srt_text;
          const cues = alignment.status === 'partial' ? null : parseSubtitleSrt(preview.srt_text);
          alignmentCueServerValues[alignment.operation_id] = cues ? renderSubtitleSrt(cues) : preview.srt_text;
          if (cues) {
            alignmentCueDrafts[alignment.operation_id] = cues;
            initializeEditorSection(alignment.operation_id, alignmentSections(alignment.operation_id), alignmentSectionIndexes, alignmentVisitedSections);
          }
        } catch { alignmentSrtDrafts[alignment.operation_id] = ''; }
      }
    }
    subtitlePollFailures = 0;
  } catch (caught) {
    workflowError.value = (caught as Error).message;
    if (!manual && ++subtitlePollFailures < 4 && subtitleLessonId.value) {
      stopSubtitlePolling();
      subtitlePoll = setTimeout(() => void refreshSubtitleWorkspace(false), SUBTITLE_POLL_INTERVAL_MS * subtitlePollFailures);
    } else if (subtitlePollFailures >= 4) {
      workflowWarning.value = 'Automatic status checks paused after repeated connection errors. Use Refresh status to try again.';
    }
  }
  finally {
    workflowLoading.value = false;
    if (subtitleWorkflow.value && !workflowError.value) scheduleSubtitlePolling(subtitleWorkflow.value);
  }
}

async function uploadSubtitleFile() {
  if (!subtitleLessonId.value || !uploadFile.value) return;
  const body = new FormData(); body.append('language', uploadLanguage.value); body.append('label', uploadLabel.value); body.append('subtitle_file', uploadFile.value);
  workflowBusy.value = true; workflowError.value = '';
  try { await request(`/api/admin/lessons/${subtitleLessonId.value}/subtitle-tracks`, 'POST', body); uploadFile.value = null; await refreshSubtitleWorkspace(); workflowNotice.value = 'Subtitle uploaded and validated. It is pending approval.'; }
  catch (caught) { workflowError.value = (caught as Error).message; }
  finally { workflowBusy.value = false; }
}
async function openUploadedSubtitle(track: ManagedSubtitleTrack) {
  uploadedCueEditorTrackId.value = track.id;
}
async function approveUploadedSubtitle(track: ManagedSubtitleTrack) {
  if (!subtitleLessonId.value || !window.confirm(`Approve “${track.filename}” as the final ${track.label} subtitle?`)) return;
  try { await request(`/api/admin/lessons/${subtitleLessonId.value}/subtitle-tracks/${track.id}/approve`, 'POST', {}); await refreshSubtitleWorkspace(); workflowNotice.value = 'Approved subtitle is final. Student playback remains disabled until you enable it.'; }
  catch (caught) { workflowError.value = (caught as Error).message; }
}
async function saveTrackSetting(track: ManagedSubtitleTrack, enabled: boolean, makeDefault = false) {
  if (!subtitleLessonId.value) return;
  if (!window.confirm(makeDefault ? `Set ${track.label} as the default student subtitle?` : `${enabled ? 'Enable' : 'Disable'} ${track.label} for student playback?`)) return;
  try { await request(`/api/admin/lessons/${subtitleLessonId.value}/subtitle-tracks/${track.id}/settings`, 'PUT', { enabled, default: makeDefault }); await refreshSubtitleWorkspace(); }
  catch (caught) { workflowError.value = (caught as Error).message; }
}
async function finalizeGeneratedSubtitle(language: 'en' | 'fil') {
  if (!subtitleLessonId.value) return;
  try {
    const response = await request(`/api/admin/lessons/${subtitleLessonId.value}/subtitle-tracks/finalize/${language}`, 'POST', {});
    const track = response.track as ManagedSubtitleTrack | undefined;
    if (!track) throw new Error('The subtitle was finalized, but the playback track was not returned. Refresh the subtitle workspace to check its status.');
    const index = uploadedTracks.value.findIndex(item => item.id === track.id);
    if (index < 0) uploadedTracks.value = [track, ...uploadedTracks.value];
    else uploadedTracks.value[index] = track;
    workflowNotice.value = `Approved ${language === 'en' ? 'English' : 'Filipino'} subtitles finalized without another AI request. The track is currently disabled for student playback.`;
  }
  catch (caught) { workflowError.value = (caught as Error).message; }
}
async function openSubtitleWorkspace(lesson: Lesson) {
  stopSubtitlePolling();
  subtitleLesson.value = lesson; subtitleLessonId.value = String(lesson.id); subtitleWorkflow.value = null;
  workflowError.value = ''; workflowNotice.value = ''; workflowWarning.value = ''; workflowBusy.value = false; subtitlePollFailures = 0;
  generationEnglishSrt.value = ''; generationEnglishSrtServer.value = ''; generationEnglishSrtUuid.value = '';
  await refreshSubtitleWorkspace();
}
function closeSubtitleWorkspace(confirmed = false) {
  if (!confirmed && hasUnsavedSubtitleEdits() && !window.confirm('You have unsaved subtitle edits. Leave this workspace and discard those edits?')) return;
  stopSubtitlePolling(); subtitleLesson.value = null; subtitleWorkflow.value = null; subtitleLessonId.value = '';
  generationEnglishSrt.value = ''; generationEnglishSrtServer.value = ''; generationEnglishSrtUuid.value = '';
}
async function loadGenerationEnglishReview() {
  const generation = subtitleWorkflow.value?.generation;
  if (!subtitleLesson.value || generation?.status !== 'ready_for_review') return;
  workflowError.value = '';
  try {
    const review = await request(`/api/admin/lessons/${subtitleLesson.value.id}/subtitle-generations/${generation.uuid}/review`);
    generationEnglishSrtUuid.value = generation.uuid;
    generationEnglishSrt.value = review.draft_srt_text || review.srt_text;
    generationEnglishSrtServer.value = review.draft_srt_text || review.srt_text;
  } catch (caught) { workflowError.value = (caught as Error).message; }
}
async function loadTimestampReview() {
  const generation = subtitleWorkflow.value?.generation;
  if (!subtitleLesson.value || !generation || !['needs_timestamp_review', 'ready_for_review'].includes(generation.status)) return;
  workflowError.value = '';
  try {
    const review = await request(`/api/admin/lessons/${subtitleLesson.value.id}/subtitle-generations/${generation.uuid}/timestamp-review`);
    timestampReviewUuid.value = generation.uuid;
    timestampIssues.value = review.issues || [];
    timestampIssueIndex.value = Math.min(timestampIssueIndex.value, Math.max(0, timestampIssues.value.length - 1));
    selectTimestampIssue();
  } catch (caught) { workflowError.value = (caught as Error).message; }
}
function selectTimestampIssue() {
  const issue = timestampIssues.value[timestampIssueIndex.value];
  timestampDraft.start = issue?.corrected && issue.effective_start !== null && issue.effective_start !== undefined ? String(issue.effective_start) : '';
  timestampDraft.end = issue?.corrected && issue.effective_end !== null && issue.effective_end !== undefined ? String(issue.effective_end) : '';
}
function moveTimestampIssue(direction: number) {
  if (!timestampIssues.value.length) return;
  if (isTimestampDraftDirty() && !window.confirm('Discard the unsaved timestamp edit and move to another word?')) return;
  timestampIssueIndex.value = (timestampIssueIndex.value + direction + timestampIssues.value.length) % timestampIssues.value.length;
  selectTimestampIssue();
}
async function saveTimestampCorrection() {
  const issue = timestampIssues.value[timestampIssueIndex.value];
  const lesson = subtitleLesson.value, generation = subtitleWorkflow.value?.generation;
  if (!issue || !lesson || !generation || generation.uuid !== timestampReviewUuid.value || subtitleDraftSaving.timestampCorrection) return;
  subtitleDraftSaving.timestampCorrection = true; workflowError.value = '';
  try {
    await request(`/api/admin/lessons/${lesson.id}/subtitle-generations/${generation.uuid}/chunks/${issue.chunk_index}/words/${issue.source_word_index}/timestamp-correction`, 'PUT', {
      word_position: issue.word_position, start_seconds: timestampDraft.start, end_seconds: timestampDraft.end,
      expected_revision: issue.correction_revision ?? null,
    });
    workflowNotice.value = 'Timestamp correction saved. Retry aggregation to rebuild the complete lesson SRT.';
    await refreshSubtitleWorkspace();
    await loadTimestampReview();
  } catch (caught) { workflowError.value = (caught as Error).message; }
  finally { subtitleDraftSaving.timestampCorrection = false; }
}
async function retryGenerationAggregation() {
  const lesson = subtitleLesson.value, generation = subtitleWorkflow.value?.generation;
  if (!lesson || !generation || generation.status !== 'needs_timestamp_review' || workflowBusy.value) return;
  workflowBusy.value = true; workflowError.value = '';
  try {
    const result = await request(`/api/admin/lessons/${lesson.id}/subtitle-generations/${generation.uuid}/aggregate`, 'POST', {});
    workflowNotice.value = result.status === 'ready' ? 'Complete lesson SRT rebuilt and ready for English review.' : 'Some timestamps still need correction.';
    timestampReviewUuid.value = '';
    await refreshSubtitleWorkspace();
    if (subtitleWorkflow.value?.generation?.status === 'needs_timestamp_review') await loadTimestampReview();
  } catch (caught) { workflowError.value = (caught as Error).message; }
  finally { workflowBusy.value = false; }
}
function openCueEditor() {
  const generation = subtitleWorkflow.value?.generation;
  if (!generation || !['needs_timestamp_review', 'ready_for_review'].includes(generation.status)) return;
  cueEditorGeneration.value = generation.uuid;
}
async function onCueEditorAggregated() {
  await refreshSubtitleWorkspace();
  workflowNotice.value = 'Corrected cue timings were aggregated into the complete English SRT.';
}
async function onFilipinoCueEditorAggregated() {
  await refreshSubtitleWorkspace();
  workflowNotice.value = 'Independently timed Filipino cues are ready for approval.';
}
async function openFilipinoReview(translation: any) {
  if (!subtitleLesson.value || !translation.generation_uuid || translation.status !== 'succeeded' || translation.source_current === false) return;
  workflowError.value = '';
  try {
    const review = await request(`/api/admin/lessons/${subtitleLesson.value.id}/subtitle-generations/${translation.generation_uuid}/filipino-translations/${translation.operation_id}`);
    if (review.source_english_version_uuid !== translation.source_english_version_uuid) throw new Error('The Filipino draft source version does not match this translation record.');
    const cues = parseSubtitleSrt(review.srt_text);
    if (!cues?.length) throw new Error('The generated Filipino SRT contains no valid cues.');
    translationCueDrafts[translation.operation_id] = cues;
    translationCueServerValues[translation.operation_id] = JSON.stringify(cues);
    filipinoReviewOperation.value = translation.operation_id;
  } catch (caught) { workflowError.value = (caught as Error).message; }
}
async function closeFilipinoCueEditor() {
  filipinoCueEditorOperation.value = null;
  await refreshSubtitleWorkspace();
}
async function saveGenerationEnglishDraft() {
  const generation = subtitleWorkflow.value?.generation;
  if (!subtitleLesson.value || !generation || generationEnglishSrtUuid.value !== generation.uuid || subtitleDraftSaving.generationDraft) return;
  subtitleDraftSaving.generationDraft = true; workflowError.value = '';
  try {
    await request(`/api/admin/lessons/${subtitleLesson.value.id}/subtitle-generations/${generation.uuid}/draft`, 'PUT', { srt_text: generationEnglishSrt.value });
    generationEnglishSrtServer.value = generationEnglishSrt.value;
    workflowNotice.value = 'English SRT draft saved. Cue indexes and timestamps remain fixed.';
  } catch (caught) { workflowError.value = (caught as Error).message; }
  finally { subtitleDraftSaving.generationDraft = false; }
}
async function approveGenerationEnglish() {
  const generation = subtitleWorkflow.value?.generation;
  if (!subtitleLesson.value || generation?.status !== 'ready_for_review' || generationEnglishSrtUuid.value !== generation.uuid || subtitleDraftSaving.generationApprove) return;
  subtitleDraftSaving.generationApprove = true; workflowError.value = '';
  try {
    await request(`/api/admin/lessons/${subtitleLesson.value.id}/subtitle-generations/${generation.uuid}/approve`, 'POST', { srt_text: generationEnglishSrt.value });
    workflowNotice.value = 'Complete lesson English subtitles approved.';
    await refreshSubtitleWorkspace();
  } catch (caught) { workflowError.value = (caught as Error).message; }
  finally { subtitleDraftSaving.generationApprove = false; }
}
function approvedGenerationDownloadUrl() {
  const generation = subtitleWorkflow.value?.generation;
  if (!generation?.approved_version_uuid) return undefined;
  return subtitleVersions.value.find(version => version.generation_uuid === generation.uuid
    && version.version_id === generation.approved_version_uuid)?.download_url;
}
async function generateEnglishTranscript() {
  if (!subtitleLesson.value || workflowBusy.value) return;
  const generation = subtitleWorkflow.value?.generation;
  const replacingApproved = generation?.status === 'english_approved';
  const processing = !!generation && ['queued', 'preparing', 'prepared', 'transcribing'].includes(generation.status);
  if (processing) return;
  if (replacingApproved && !window.confirm('Generate a replacement English subtitle draft? The current approved subtitles will remain in place unless you approve the replacement.')) return;
  if (!window.confirm(isCombinedWhisper1()
    ? 'Prepare lesson audio and generate English subtitles with word timestamps in one OpenAI Whisper-1 request per audio chunk? OpenAI may charge for transcription.'
    : 'Prepare lesson audio and queue English transcription? The assigned provider may charge for transcription.')) return;
  workflowBusy.value = true; workflowError.value = '';
  try {
    await request(`/api/admin/lessons/${subtitleLesson.value.id}/subtitle-workflow/transcribe`, 'POST', { replace_approved: replacingApproved });
    workflowNotice.value = isCombinedWhisper1() ? 'Audio preparation queued. Transcription and word timestamps will be generated together.' : '';
    await refreshSubtitleWorkspace();
  }
  catch (caught) {
    const requestError = (caught as Error).message;
    await refreshSubtitleWorkspace();
    if (!subtitleWorkflow.value?.preparations.some(preparation => preparation.status === 'failed')) workflowError.value = requestError;
  }
  finally { workflowBusy.value = false; }
}
async function saveEnglishTranscript(transcriptId: number) {
  if (!subtitleLesson.value || subtitleDraftSaving[`transcript-${transcriptId}`]) return;
  subtitleDraftSaving[`transcript-${transcriptId}`] = true;
  try { await request(`/api/admin/lessons/${subtitleLesson.value.id}/transcripts/${transcriptId}/draft`, 'PUT', { text: transcriptDrafts[transcriptId] }); transcriptServerValues[transcriptId] = transcriptDrafts[transcriptId]; workflowNotice.value = 'English transcript draft saved.'; await refreshSubtitleWorkspace(); }
  catch (caught) { workflowError.value = (caught as Error).message; }
  finally { subtitleDraftSaving[`transcript-${transcriptId}`] = false; }
}
async function approveEnglishTranscript(transcriptId: number) {
  if (!subtitleLesson.value || subtitleDraftSaving[`approve-transcript-${transcriptId}`]) return;
  subtitleDraftSaving[`approve-transcript-${transcriptId}`] = true;
  try {
    await request(`/api/admin/lessons/${subtitleLesson.value.id}/transcripts/${transcriptId}/draft`, 'PUT', { text: transcriptDrafts[transcriptId] });
    await request(`/api/admin/lessons/${subtitleLesson.value.id}/transcripts/${transcriptId}/approve`, 'POST', { language: 'en' });
    workflowNotice.value = 'English transcript approved.'; await refreshSubtitleWorkspace();
  }
  catch (caught) { workflowError.value = (caught as Error).message; }
  finally { subtitleDraftSaving[`approve-transcript-${transcriptId}`] = false; }
}
async function alignEnglishTranscript(transcriptId: number) {
  if (!subtitleLesson.value) return;
  workflowBusy.value = true; workflowError.value = '';
  try { await request(`/api/admin/lessons/${subtitleLesson.value.id}/whisperx-alignments`, 'POST', { transcript_operation_id: transcriptId }); await refreshSubtitleWorkspace(); }
  catch (caught) { workflowError.value = (caught as Error).message; }
  finally { workflowBusy.value = false; }
}
async function approveEnglishSubtitle(alignmentId: number) {
  const sections = alignmentSections(alignmentId);
  if (!subtitleLesson.value || subtitleDraftSaving[`approve-alignment-${alignmentId}`] || sectionProgress(sections, alignmentVisitedSections, alignmentId).reviewed < sections.length || isAlignmentDraftDirty(alignmentId)) return;
  subtitleDraftSaving[`approve-alignment-${alignmentId}`] = true;
  try {
    await request(`/api/admin/lessons/${subtitleLesson.value.id}/subtitles/${alignmentId}/en/approve`, 'POST', { srt_text: alignmentCueDrafts[alignmentId] ? renderSubtitleSrt(alignmentCueDrafts[alignmentId]) : alignmentSrtDrafts[alignmentId] });
    workflowNotice.value = isCombinedWhisper1() ? 'English subtitles and word timestamps approved.' : 'English subtitle version approved.';
    await refreshSubtitleWorkspace();
  } catch (caught) { workflowError.value = (caught as Error).message; }
  finally { subtitleDraftSaving[`approve-alignment-${alignmentId}`] = false; }
}
async function saveEnglishSubtitleDraft(alignmentId: number) {
  if (!subtitleLesson.value || subtitleDraftSaving[`alignment-${alignmentId}`]) return;
  const srtText = alignmentCueDrafts[alignmentId] ? renderSubtitleSrt(alignmentCueDrafts[alignmentId]) : alignmentSrtDrafts[alignmentId];
  subtitleDraftSaving[`alignment-${alignmentId}`] = true;
  workflowError.value = '';
  try {
    await request(`/api/admin/lessons/${subtitleLesson.value.id}/whisperx-alignments/${alignmentId}/draft`, 'PUT', { srt_text: srtText });
    alignmentCueServerValues[alignmentId] = srtText;
    alignmentSrtDrafts[alignmentId] = srtText;
    workflowNotice.value = 'English subtitle changes saved as a private draft. They are not approved yet.';
  } catch (caught) { workflowError.value = (caught as Error).message; }
  finally { subtitleDraftSaving[`alignment-${alignmentId}`] = false; }
}
async function generateFilipinoTranslation(transcriptId: number, alignmentId: number, versionId: string) {
  if (!subtitleLesson.value) return;
  if (!window.confirm('Queue a Filipino translation from the approved English transcript? The assigned provider may charge for translation.')) return;
  workflowBusy.value = true; workflowError.value = '';
  try { await request(`/api/admin/lessons/${subtitleLesson.value.id}/transcripts/${transcriptId}/translate`, 'POST', { source_alignment_operation_id: alignmentId, source_english_srt_version_id: versionId }); await refreshSubtitleWorkspace(); }
  catch (caught) { workflowError.value = (caught as Error).message; }
  finally { workflowBusy.value = false; }
}
async function generateGenerationFilipinoTranslation() {
  const generation = subtitleWorkflow.value?.generation;
  if (!subtitleLesson.value || !generation?.uuid || !generation.approved_version_uuid) return;
  if (!window.confirm('Queue a Filipino translation from the currently approved English subtitles? The assigned provider may charge for translation.')) return;
  workflowBusy.value = true; workflowError.value = '';
  try {
    await request(`/api/admin/lessons/${subtitleLesson.value.id}/subtitle-generations/${generation.uuid}/filipino-translations`, 'POST', { english_version_uuid: generation.approved_version_uuid });
    workflowNotice.value = 'Filipino translation queued from the approved English generation.';
    await refreshSubtitleWorkspace();
  } catch (caught) { workflowError.value = (caught as Error).message; }
  finally { workflowBusy.value = false; }
}
async function saveFilipinoTranslation(translationId: number) {
  if (!subtitleLesson.value || subtitleDraftSaving[`translation-${translationId}`]) return;
  subtitleDraftSaving[`translation-${translationId}`] = true;
  try {
    const cues = translationCueDrafts[translationId];
    const translation = subtitleWorkflow.value?.translations.find(item => Number(item.operation_id) === translationId);
    if (translation?.generation_uuid && cues?.length) {
      await request(`/api/admin/lessons/${subtitleLesson.value.id}/subtitle-generations/${translation.generation_uuid}/filipino-translations/${translationId}/draft`, 'PUT', { srt_text: renderSubtitleSrt(cues) });
      translationCueServerValues[translationId] = JSON.stringify(cues);
      workflowNotice.value = 'Filipino subtitle changes saved as a private generation draft.';
      await refreshSubtitleWorkspace();
      return;
    }
    await request(`/api/admin/lessons/${subtitleLesson.value.id}/translations/${translationId}/draft`, 'PUT', cues?.length ? { cues: cues.map(({ index, text }) => ({ index, text })) } : { text: translationDrafts[translationId] });
    if (cues?.length) translationCueServerValues[translationId] = JSON.stringify(cues);
    else translationServerValues[translationId] = translationDrafts[translationId];
    workflowNotice.value = 'Filipino subtitle changes saved.';
    await refreshSubtitleWorkspace();
  }
  catch (caught) { workflowError.value = (caught as Error).message; }
  finally { subtitleDraftSaving[`translation-${translationId}`] = false; }
}
async function approveFilipinoSubtitle(translationId: number) {
  if (!subtitleLesson.value || subtitleDraftSaving[`approve-translation-${translationId}`]) return;
  const sections = translationSections(translationId);
  if (sections.length && sectionProgress(sections, translationVisitedSections, translationId).reviewed < sections.length) return;
  subtitleDraftSaving[`approve-translation-${translationId}`] = true;
  const file = subtitleFiles[translationId];
  const body = file ? new FormData() : {};
  if (file && body instanceof FormData) body.append('srt_file', file);
  try {
    const cues = translationCueDrafts[translationId];
    const translation = subtitleWorkflow.value?.translations.find(item => Number(item.operation_id) === translationId);
    if (translation?.generation_uuid && cues?.length) {
      const generationUrl = `/api/admin/lessons/${subtitleLesson.value.id}/subtitle-generations/${translation.generation_uuid}/filipino-translations/${translationId}`;
      if (!translation.cue_editor_active) await request(`${generationUrl}/draft`, 'PUT', { srt_text: renderSubtitleSrt(cues) });
      await request(`${generationUrl}/approve`, 'POST', body);
      delete subtitleFiles[translationId]; workflowNotice.value = 'Filipino subtitle version approved.'; await refreshSubtitleWorkspace();
      return;
    }
    await request(`/api/admin/lessons/${subtitleLesson.value.id}/translations/${translationId}/draft`, 'PUT', cues?.length ? { cues: cues.map(({ index, text }) => ({ index, text })) } : { text: translationDrafts[translationId] });
    await request(`/api/admin/lessons/${subtitleLesson.value.id}/subtitles/${translationId}/fil/approve`, 'POST', body);
    delete subtitleFiles[translationId]; workflowNotice.value = 'Filipino subtitle version approved.'; await refreshSubtitleWorkspace();
  } catch (caught) { workflowError.value = (caught as Error).message; }
  finally { subtitleDraftSaving[`approve-translation-${translationId}`] = false; }
}
let searchTimer: ReturnType<typeof setTimeout>;
function searchChanged() { clearTimeout(searchTimer); page.value = 1; searchTimer = setTimeout(load, 250); }
onMounted(() => { window.addEventListener('beforeunload', warnBeforeUnload); window.addEventListener('subtitle-audio-play', onOtherSubtitleAudioPlay); resetForm(); void load(); });
onUnmounted(() => { stopSubtitlePolling(); window.removeEventListener('beforeunload', warnBeforeUnload); window.removeEventListener('subtitle-audio-play', onOtherSubtitleAudioPlay); transcriptAudio.value?.pause(); });
</script>

<template>
  <div v-if="subtitleLesson" class="subtitle-management-workspace">
    <header class="subtitle-workspace-header"><button class="secondary-button" type="button" @click="confirmCloseSubtitleWorkspace">← Curriculum</button><div><p class="eyebrow">CURRICULUM · LESSONS</p><h2>{{ subtitleLesson.title }} · Subtitle Management</h2></div></header>
    <p v-if="workflowError" class="student-error" role="alert">{{ workflowError }}</p>
    <p v-if="workflowNotice" class="category-notice" role="status">{{ workflowNotice }}</p>
    <p v-if="workflowWarning" class="subtitle-worker-warning" role="status">{{ workflowWarning }}</p>
    <p v-if="workflowLoading && !subtitleWorkflow" class="category-empty-state">Loading subtitle workflow…</p>
    <section class="lesson-list-panel subtitle-workflow-section">
      <h3>How to Prepare Your Lesson Subtitles</h3>
      <ol><li>Choose existing subtitle files or generate new English subtitles.</li><li>Upload prepared files here, or use AI only when needed.</li><li>Review and correct subtitles in the editor when necessary, then approve them.</li><li>Choose approved subtitle tracks for students and preview the player.</li></ol>
    </section>
    <details class="subtitle-workflow-collapse" open>
      <summary><strong>1. Upload Existing Subtitles</strong><span>Upload prepared SRT or VTT files. Multiple files and languages are supported.</span></summary>
      <section class="lesson-list-panel subtitle-workflow-section">
        <div class="subtitle-upload-form">
          <label>Language code<input v-model="uploadLanguage" maxlength="35" placeholder="en, fil, es, fr"></label>
          <label>Language name<input v-model="uploadLabel" maxlength="80" placeholder="Language name"></label>
          <label>Subtitle file<input type="file" accept=".srt,.vtt,application/x-subrip,text/vtt" @change="uploadFile = ($event.target as HTMLInputElement).files?.[0] || null"></label>
          <button class="primary" type="button" :disabled="workflowBusy || !uploadFile" @click="uploadSubtitleFile">Upload Subtitles</button>
        </div>
        <article v-for="track in uploadedTracks" :key="track.id" class="subtitle-operation-row">
          <div class="subtitle-operation-heading"><strong>{{ track.label }} · {{ track.filename }}</strong><span class="category-state" :class="track.approval_status === 'approved' ? 'available' : 'archived'">{{ track.approval_status === 'approved' ? 'Approved · final' : 'Pending approval' }}</span></div>
          <small>{{ track.format }} · Uploaded {{ new Date(track.uploaded_at).toLocaleString() }} · {{ track.source_type }}</small>
          <div class="subtitle-actions">
            <button class="primary" type="button" :disabled="track.approval_status === 'approved'" @click="approveUploadedSubtitle(track)">Approve as Final Subtitle</button>
            <button class="secondary-button" type="button" @click="openUploadedSubtitle(track)">Open in Subtitle Editor</button>
            <button v-if="track.approval_status === 'approved'" class="secondary-button" type="button" @click="saveTrackSetting(track, !track.student_enabled)">{{ track.student_enabled ? 'Disable Subtitle' : 'Enable for Student Playback' }}</button>
            <button v-if="track.approval_status === 'approved' && track.student_enabled" class="secondary-button" type="button" @click="saveTrackSetting(track, true, true)">Set as Default</button>
            <span v-if="track.student_enabled" class="category-state available">{{ track.is_default ? 'Enabled · default' : 'Enabled for students' }}</span>
          </div>
        </article>
        <SubtitleCueEditor v-if="uploadedCueEditorTrackId" :lesson-id="subtitleLesson.id" :lesson-title="subtitleLesson.title" :user-id="userId" :track-id="uploadedCueEditorTrackId" @close="uploadedCueEditorTrackId = null; refreshSubtitleWorkspace()" @aggregated="refreshSubtitleWorkspace()" />
        <p v-if="uploadedTracks.length === 0" class="category-empty-state">No uploaded subtitle files yet.</p>
      </section>
    </details>
    <template v-if="subtitleWorkflow">
      <!--<div v-if="subtitleWorkflow.transcripts.some(item => item.audio?.url)" class="subtitle-shared-audio" aria-label="Shared lesson audio player">
        <strong>Lesson recording</strong>
        <div class="subtitle-shared-audio-controls"><button class="secondary-button" type="button" :disabled="!transcriptAudioUrl" aria-label="Seek backward 10 seconds" @click="skipTranscriptAudio(-10)">−10s</button><audio ref="transcriptAudio" :src="transcriptAudioUrl || undefined" controls preload="metadata" aria-label="Full lesson audio" @play="onTranscriptAudioPlay" @loadstart="transcriptAudioLoading = true" @loadedmetadata="seekTranscriptAudio" @error="transcriptAudioLoading = false; transcriptAudioError = 'The prepared lesson audio could not be loaded.'"></audio><button class="secondary-button" type="button" :disabled="!transcriptAudioUrl" aria-label="Seek forward 10 seconds" @click="skipTranscriptAudio(10)">+10s</button></div>
        <small v-if="transcriptAudioLoading" class="muted" role="status">Loading prepared lesson audio…</small>
        <small v-if="transcriptAudioError" class="student-error" role="alert">{{ transcriptAudioError }}</small>
        <small v-else class="muted">Select a transcript section to seek to its position. Audio time starts at the prepared audio timeline offset.</small>
      </div>
      <p v-else-if="subtitleWorkflow.transcripts.length" class="category-empty-state">The full-length prepared audio is unavailable for these transcript records.</p>-->
      <details class="subtitle-workflow-collapse"><summary><strong>2. Generate New Subtitles</strong><span>Use AI when an existing subtitle file is unavailable or unsuitable.</span></summary>
      <section class="lesson-list-panel subtitle-workflow-section">
        <div class="subtitle-workflow-toolbar"><span class="muted">Status refreshes while queue work is active.</span><button class="secondary-button" type="button" :disabled="workflowLoading" @click="refreshSubtitleWorkspace()">{{ workflowLoading ? 'Refreshing…' : 'Refresh status' }}</button></div>
        <div class="category-editor-heading"><div><h3>{{ isCombinedWhisper1() ? 'English Transcription & Word Timestamps' : 'English transcript' }}</h3><p class="muted">{{ isCombinedWhisper1() ? 'Generate English subtitles with word-level timestamps using OpenAI Whisper-1 in a single transcription request per audio chunk.' : 'Prepare audio, transcribe, edit, approve, then align with WhisperX.' }}</p></div><span class="category-state" :class="isCombinedWhisper1() ? (subtitleWorkflow.alignments.some(item => item.processing_method === 'openai_whisper1' && (item.status === 'succeeded' || item.review_available)) ? 'available' : 'unavailable') : (subtitleWorkflow.transcripts.some(item => item.approved) ? 'available' : 'unavailable')">{{ isCombinedWhisper1() ? (subtitleWorkflow.alignments.some(item => item.processing_method === 'openai_whisper1' && item.status === 'partial') ? 'Partial timestamps · review required' : subtitleWorkflow.alignments.some(item => item.processing_method === 'openai_whisper1' && item.status === 'succeeded') ? 'Word timestamps ready for review' : subtitleWorkflow.alignments.some(item => item.processing_method === 'openai_whisper1' && item.status === 'failed') ? 'Timestamp generation failed' : 'Awaiting transcription') : (subtitleWorkflow.transcripts.some(item => item.approved) ? 'Transcript approved' : 'Needs review') }}</span></div>
        <p class="subtitle-credit-notice">OpenAI credits are limited. Please prioritize uploading an existing subtitle file whenever possible.</p><button class="primary" :class="{ 'generated-subtitles-button': subtitleWorkflow.generation && ['ready_for_review', 'english_approved'].includes(subtitleWorkflow.generation.status) }" type="button" :aria-busy="workflowBusy || (!!subtitleWorkflow.generation && ['queued', 'preparing', 'prepared', 'transcribing'].includes(subtitleWorkflow.generation.status))" :disabled="workflowBusy || (!!subtitleWorkflow.generation && ['queued', 'preparing', 'prepared', 'transcribing'].includes(subtitleWorkflow.generation.status))" @click="generateEnglishTranscript"><span v-if="workflowBusy || (!!subtitleWorkflow.generation && ['queued', 'preparing', 'prepared', 'transcribing'].includes(subtitleWorkflow.generation.status))" class="subtitle-generation-spinner" aria-hidden="true"></span>{{ workflowBusy ? 'Generating…' : subtitleWorkflow.generation?.status === 'ready_for_review' || subtitleWorkflow.generation?.status === 'english_approved' ? 'English Subtitles Generated' : subtitleWorkflow.generation?.status === 'failed' || subtitleWorkflow.generation?.status === 'needs_timestamp_review' ? 'Retry English Subtitle Generation' : 'Generate English Subtitles' }}</button>
        <p class="muted">{{ isCombinedWhisper1() ? 'Transcribing audio and generating word timestamps...' : 'Audio preparation and transcription run in the background. Transcription uses the assigned provider.' }}</p>
        <details v-for="prep in subtitleWorkflow.preparations" :key="prep.operation_id" class="subtitle-preparation-details"><summary><strong>Audio Preparation #{{ prep.operation_id }}</strong><span class="category-state" :class="prep.status === 'succeeded' ? 'available' : prep.status === 'failed' ? 'unavailable' : 'archived'">{{ prep.status === 'succeeded' ? 'Audio ready' : prep.status === 'processing' ? 'Preparing audio' : prep.status }}</span></summary><div class="subtitle-operation-row">
          <strong>Audio preparation #{{ prep.operation_id }}</strong><span class="category-state" :class="prep.status === 'succeeded' ? 'available' : prep.status === 'failed' ? 'unavailable' : 'archived'">{{ prep.status === 'succeeded' ? 'Audio ready' : prep.status === 'processing' ? 'Preparing audio' : prep.status }}</span>
          <p v-if="prep.error_message" class="student-error">{{ prep.error_message }}</p>
          <small v-if="prep.status === 'queued'">Waiting for the {{ prep.queue?.queue || 'audio preparation' }} queue worker.</small>
          <small v-if="prep.status === 'succeeded' && !prep.chunks.length">Audio preparation finished; waiting for {{ isCombinedWhisper1() ? 'transcription and word timestamps' : 'transcript status' }}.</small>
          <small v-for="chunk in prep.chunks" :key="chunk.operation_id || chunk.offset_seconds">{{ isCombinedWhisper1() ? 'Subtitle chunk' : 'Transcript chunk' }} {{ chunk.operation_id || 'pending' }} · {{ Number(chunk.offset_seconds || 0).toFixed(3) }}s · {{ isCombinedWhisper1() && chunk.subtitle_status === 'failed' ? 'timestamp generation failed' : isCombinedWhisper1() && chunk.subtitle_status === 'partial' ? 'partial timestamps · review required' : chunk.status === 'succeeded' ? (isCombinedWhisper1() ? 'transcribed and timestamped' : 'transcribed') : chunk.status === 'processing' ? (isCombinedWhisper1() ? 'transcribing and timing' : 'transcribing') : chunk.status === 'queued' ? `waiting in ${chunk.queue?.queue || 'default'} queue` : chunk.status }}</small>
          <template v-for="chunk in prep.chunks" :key="`timing-error-${chunk.operation_id}`"><small v-if="chunk.subtitle_error_message || chunk.subtitle_warning" class="student-error">Chunk {{ chunk.operation_id }} · {{ chunk.subtitle_warning || chunk.subtitle_error_message }}</small></template>
          <small v-for="chunk in failedTranscriptionChunks(prep)" :key="`error-${chunk.operation_id}`" class="student-error">{{ isCombinedWhisper1() ? 'Transcription and timestamp generation' : 'Transcription' }} chunk {{ chunk.operation_id }} failed{{ chunk.error_code ? ` (${chunk.error_code})` : '' }}: {{ chunk.error_message || 'No error detail was recorded.' }}</small>
          <small v-if="preparationHasFailedChunk(prep)" class="student-error">A {{ isCombinedWhisper1() ? 'transcription and timestamp' : 'transcription' }} chunk failed. Check the operation error before retrying generation.</small>
        </div></details>
        <article v-for="transcript in subtitleWorkflow.transcripts.filter(item => item.processing_method !== 'openai_whisper1')" :key="transcript.operation_id" class="subtitle-operation-row">
          <div class="subtitle-operation-heading"><strong>Transcript #{{ transcript.operation_id }}</strong><span class="category-state" :class="transcript.approved ? 'available' : transcript.status === 'failed' ? 'unavailable' : 'archived'">{{ transcript.approved ? 'Approved' : transcript.status === 'succeeded' ? 'Pending review' : transcript.status }}</span></div>
          <small>Timeline offset {{ Number(transcript.offset_seconds || 0).toFixed(3) }} seconds · {{ (transcriptDrafts[transcript.operation_id] || '').length.toLocaleString() }} characters</small>
          <button v-if="transcript.audio?.url" class="secondary-button subtitle-audio-seek" type="button" @click="selectTranscriptAudio(transcript)">Listen from {{ formatAudioTime(Number(transcript.offset_seconds || 0) - Number(transcript.audio.timeline_start_seconds || 0)) }}</button>
          <small v-if="transcript.recovered_artifact" class="subtitle-recovery-note">Recovered from existing private files. This is a new draft awaiting review. Historical alignment input association is unverified.</small>
          <small v-if="transcript.recovered_artifact" v-for="candidate in transcript.recovery_details?.source_audio_candidates || []" :key="candidate.sha256" class="muted">Audio candidate {{ candidate.path }} · SHA-256 {{ candidate.sha256 }}</small>
          <p v-if="transcript.error_message" class="student-error">{{ transcript.error_message }}</p>
          <div class="subtitle-editor-toolbar transcript-editor-toolbar"><div class="subtitle-editor-context"><strong>{{ subtitleLesson.title }} · English transcript</strong><small>Timeline offset {{ Number(transcript.offset_seconds || 0).toFixed(3) }}s · {{ (transcriptDrafts[transcript.operation_id] || '').length.toLocaleString() }} characters</small><span class="category-state" :class="transcript.approved ? 'available' : transcript.status === 'failed' ? 'unavailable' : 'archived'">{{ transcript.approved ? 'Approved' : transcript.status === 'succeeded' ? 'Pending review' : transcript.status }}</span></div><div class="subtitle-section-actions"><button class="secondary-button" type="button" :disabled="transcript.status !== 'succeeded' || subtitleDraftSaving[`transcript-${transcript.operation_id}`]" @click="saveEnglishTranscript(transcript.operation_id)">{{ subtitleDraftSaving[`transcript-${transcript.operation_id}`] ? 'Saving…' : 'Save Changes' }}</button><button class="secondary-button" type="button" :disabled="transcript.status !== 'succeeded' || transcript.approved || subtitleDraftSaving[`approve-transcript-${transcript.operation_id}`]" @click="approveEnglishTranscript(transcript.operation_id)">Approve English transcript</button><button class="secondary-button" type="button" :disabled="!transcript.approved || workflowBusy" @click="alignEnglishTranscript(transcript.operation_id)">Align with WhisperX</button></div></div>
          <textarea class="subtitle-long-editor english-transcript-editor" v-model="transcriptDrafts[transcript.operation_id]" :disabled="transcript.status !== 'succeeded'" rows="12" aria-label="English transcript draft"></textarea>
        </article>
      </section>

      <section v-if="subtitleWorkflow.generation" class="lesson-list-panel subtitle-workflow-section">
        <div class="category-editor-heading"><div><h3>Complete lesson English subtitles</h3><p class="muted">This review uses the active generation’s validated lesson-wide SRT. Chunk results cannot be approved separately.</p></div><span class="category-state" :class="subtitleWorkflow.generation.status === 'english_approved' ? 'available' : subtitleWorkflow.generation.status === 'ready_for_review' ? 'available' : subtitleWorkflow.generation.status === 'failed' || subtitleWorkflow.generation.status === 'superseded' ? 'unavailable' : 'archived'">{{ subtitleWorkflow.generation.status === 'english_approved' ? 'English approved' : subtitleWorkflow.generation.status === 'ready_for_review' ? 'Ready for English review' : subtitleWorkflow.generation.status === 'needs_timestamp_review' ? 'Needs timestamp review' : subtitleWorkflow.generation.status === 'failed' ? 'Generation failed' : subtitleWorkflow.generation.status === 'superseded' ? 'Superseded' : 'Generation processing' }}</span></div>
        <small>Generation {{ subtitleWorkflow.generation.uuid }} · {{ subtitleWorkflow.generation.succeeded_chunk_count }}/{{ subtitleWorkflow.generation.expected_chunk_count }} chunks succeeded</small>
        <p v-if="subtitleWorkflow.generation.error_message" class="student-error" role="alert">{{ subtitleWorkflow.generation.error_message }}</p>
        <SubtitleCueEditor v-if="cueEditorGeneration" :lesson-id="subtitleLesson.id" :lesson-title="subtitleLesson.title" :user-id="userId" :generation-uuid="cueEditorGeneration" @close="cueEditorGeneration = ''; refreshSubtitleWorkspace()" @aggregated="onCueEditorAggregated" />
        <div v-else-if="['needs_timestamp_review', 'ready_for_review'].includes(subtitleWorkflow.generation.status)" class="subtitle-operation-row">
          <p>Review subtitle cues and adjust millisecond timing. Cue text and original word timestamps remain preserved as source data.</p>
          <button class="primary" type="button" @click="openCueEditor">Open cue correction editor</button>
        </div>
        <p v-if="subtitleWorkflow.generation.status !== 'ready_for_review' && subtitleWorkflow.generation.status !== 'english_approved' && !subtitleWorkflow.generation.error_message" class="muted">The complete lesson SRT will be available after every expected chunk succeeds validation.</p>
        <button v-if="subtitleWorkflow.generation.status === 'ready_for_review' && generationEnglishSrtUuid !== subtitleWorkflow.generation.uuid" class="primary" type="button" :disabled="workflowLoading" @click="loadGenerationEnglishReview">Review complete lesson SRT</button>
        <div v-if="subtitleWorkflow.generation.status === 'ready_for_review' && generationEnglishSrtUuid === subtitleWorkflow.generation.uuid" class="subtitle-operation-row">
          <label class="subtitle-fallback-label" for="generation-english-srt">English SRT · edit text only</label>
          <textarea id="generation-english-srt" v-model="generationEnglishSrt" class="subtitle-long-editor" rows="18" aria-label="Complete lesson English SRT"></textarea>
          <small>Approval verifies every cue index and timestamp against the generated baseline.</small>
          <div class="subtitle-actions"><button class="secondary-button" type="button" :disabled="subtitleDraftSaving.generationDraft" @click="saveGenerationEnglishDraft">{{ subtitleDraftSaving.generationDraft ? 'Saving…' : 'Save Changes' }}</button><button class="primary" type="button" :disabled="subtitleDraftSaving.generationApprove" @click="approveGenerationEnglish">{{ subtitleDraftSaving.generationApprove ? 'Approving…' : 'Approve English subtitles' }}</button></div>
        </div>
        <a v-if="subtitleWorkflow.generation.status === 'english_approved' && subtitleWorkflow.generation.approved_version_uuid" class="text-link" :href="approvedGenerationDownloadUrl()">Download approved English SRT</a>
        <button v-if="subtitleWorkflow.generation.status === 'english_approved' && subtitleWorkflow.generation.approved_version_uuid" class="secondary-button" type="button" @click="finalizeGeneratedSubtitle('en')">Finalize English Subtitle</button>
        <div v-if="subtitleWorkflow.generation.status === 'english_approved' && subtitleWorkflow.generation.approved_version_uuid" class="subtitle-actions">
          <button class="primary" type="button" :disabled="workflowBusy" @click="generateGenerationFilipinoTranslation">{{ workflowBusy ? 'Queueing…' : 'Translate approved English subtitles into Filipino' }}</button>
          <a v-if="subtitleWorkflow.generation.filipino_version_uuid" class="text-link" :href="`/api/admin/lessons/${subtitleLesson.id}/subtitle-generations/${subtitleWorkflow.generation.uuid}/filipino-versions/${subtitleWorkflow.generation.filipino_version_uuid}/download`">Download approved Filipino SRT</a>
        </div>
      </section>

      <section v-if="!subtitleWorkflow.generation || subtitleWorkflow.generation.processing_method !== 'openai_whisper1'" class="lesson-list-panel subtitle-workflow-section">
        <div class="category-editor-heading"><div><h3>{{ isCombinedWhisper1() ? 'English subtitles & word timestamps' : 'English subtitles' }}</h3><p class="muted">{{ isCombinedWhisper1() ? 'Review and edit the Whisper-1 transcript and timestamps generated together. Approve the English subtitles before requesting Filipino translation.' : 'Review the timed SRT, edit if needed, then approve an immutable version.' }}</p></div></div>
        <p v-if="!subtitleWorkflow.alignments.length" class="category-empty-state">{{ isCombinedWhisper1() ? 'Transcribing audio and generating word timestamps...' : 'No timing jobs yet. Approve an English transcript, then run the selected subtitle processing method.' }}</p>
        <p v-if="isCombinedWhisper1() && subtitleWorkflow.alignments.some(item => item.processing_method === 'openai_whisper1' && item.status === 'succeeded' && item.timestamps_complete === true)" class="category-notice" role="status">English subtitles and word timestamps generated. Review and edit the subtitle draft before approval.</p>
        <article v-for="alignment in subtitleWorkflow.alignments" :key="alignment.operation_id" class="subtitle-operation-row">
          <div class="subtitle-operation-heading"><strong>{{ isCombinedWhisper1() ? 'Whisper-1 subtitles #' : 'Alignment #' }}{{ alignment.operation_id }}</strong><span class="category-state" :class="alignment.approved ? 'available' : alignment.status === 'failed' ? 'unavailable' : alignment.status === 'partial' ? 'unavailable' : 'archived'">{{ alignment.approved ? 'Approved' : alignment.status === 'partial' ? 'Partial · timing review required' : alignment.status === 'succeeded' ? (isCombinedWhisper1() ? 'Pending subtitle review' : 'Pending subtitle review') : alignment.status }}</span></div>
          <small>Method: {{ processingMethodLabel(alignment.processing_method) }}<template v-if="alignment.effective_method && alignment.effective_method !== alignment.processing_method"> · Used {{ processingMethodLabel(alignment.effective_method) }}</template></small>
          <small v-if="alignment.fallback_reason" class="subtitle-recovery-note">Fallback: {{ alignment.fallback_reason }}</small>
          <p v-if="alignment.warning" class="student-error" role="alert">{{ alignment.warning }}</p>
          <small v-if="alignment.total_words !== null && alignment.total_words !== undefined"><template v-if="alignment.audio_duration_seconds">{{ Number(alignment.audio_duration_seconds).toFixed(1) }}s audio · </template>Timed {{ alignment.successfully_aligned_words ?? 0 }} of {{ alignment.total_words }} words · {{ alignment.missing_or_unreliable_words ?? 0 }} missing or unreliable<template v-if="alignment.low_score_word_count"> · {{ alignment.low_score_word_count }} low-score</template><template v-if="alignment.overlap_duplicate_word_count"> · {{ alignment.overlap_duplicate_word_count }} overlapping duplicate(s) omitted</template><template v-if="alignment.api_usage?.audio_minutes"> · API audio {{ Number(alignment.api_usage.audio_minutes * 60).toFixed(1) }}s</template><template v-if="alignment.request_duration_ms"> · Request {{ (alignment.request_duration_ms / 1000).toFixed(1) }}s</template><template v-if="alignment.timeline_offset_seconds"> · Lesson offset {{ Number(alignment.timeline_offset_seconds).toFixed(3) }}s</template></small>
          <details v-if="alignment.missing_words?.length || alignment.added_api_words?.length || alignment.ambiguous_words?.length" class="subtitle-operation-diagnostics">
            <summary>Transcript timing differences</summary>
            <small v-for="(item, index) in alignment.missing_words || []" :key="`missing-${index}`">Missing timing · {{ item.word }} (token {{ item.source_token_index + 1 }})</small>
            <small v-for="(item, index) in alignment.added_api_words || []" :key="`added-${index}`">Additional API word · {{ item.word }} (API word {{ item.api_word_index + 1 }})</small>
            <small v-for="(item, index) in alignment.ambiguous_words || []" :key="`ambiguous-${index}`">Ambiguous match · {{ item.word }} (token {{ item.source_token_index + 1 }})</small>
          </details>
          <p v-if="alignment.error_message" class="student-error">{{ alignment.error_message }}</p>
          <small v-if="alignment.status === 'queued'">Waiting for the {{ alignment.queue?.queue || 'WhisperX alignment' }} queue worker.</small>
          <small v-if="alignment.status === 'processing'">{{ alignment.transcript_chunk_number && alignment.transcript_chunk_count ? `Processing transcript chunk ${alignment.transcript_chunk_number} of ${alignment.transcript_chunk_count}` : 'Processing the approved transcript' }} · process status is checked against its saved identity.</small>
          <small v-if="alignment.recovered_artifact" class="subtitle-recovery-note">Recovered alignment draft. Historical audio input association is unverified; timestamps are relative to the supplied chunk with no original lesson offset applied.</small>
          <template v-if="alignment.status === 'succeeded' || alignment.review_available">
            <div v-if="alignmentCueDrafts[alignment.operation_id]?.length" class="subtitle-section-editor">
              <div class="subtitle-editor-toolbar">
                <div class="subtitle-editor-context"><strong>{{ subtitleLesson.title }} · English subtitles</strong><small>{{ currentSection(alignmentSections(alignment.operation_id), alignmentSectionIndexes, alignment.operation_id)?.range }} · Section {{ (alignmentSectionIndexes[alignment.operation_id] ?? 0) + 1 }} of {{ alignmentSections(alignment.operation_id).length }}</small><span class="category-state" :class="alignment.approved ? 'available' : 'archived'">{{ alignment.approved ? 'Approved · revise' : 'Pending review' }}</span></div>
                <label class="subtitle-section-picker">Go to section<select :value="alignmentSectionIndexes[alignment.operation_id] ?? 0" @change="navigateSection(alignment.operation_id, alignmentSections(alignment.operation_id), alignmentSectionIndexes, alignmentVisitedSections, $event)"><option v-for="(section, sectionIndex) in alignmentSections(alignment.operation_id)" :key="section.key" :value="sectionIndex">Section {{ sectionIndex + 1 }} · {{ section.range }}</option></select></label>
                <div class="subtitle-section-navigation"><button type="button" class="secondary-button" :disabled="(alignmentSectionIndexes[alignment.operation_id] ?? 0) <= 0" @click="navigateSection(alignment.operation_id, alignmentSections(alignment.operation_id), alignmentSectionIndexes, alignmentVisitedSections, (alignmentSectionIndexes[alignment.operation_id] ?? 0) - 1)">Previous Section</button><button type="button" class="secondary-button" :disabled="(alignmentSectionIndexes[alignment.operation_id] ?? 0) >= alignmentSections(alignment.operation_id).length - 1" @click="navigateSection(alignment.operation_id, alignmentSections(alignment.operation_id), alignmentSectionIndexes, alignmentVisitedSections, (alignmentSectionIndexes[alignment.operation_id] ?? 0) + 1)">Next Section</button></div>
                <div class="subtitle-section-progress"><span>Review progress · {{ sectionProgress(alignmentSections(alignment.operation_id), alignmentVisitedSections, alignment.operation_id).reviewed }}/{{ alignmentSections(alignment.operation_id).length }} sections ({{ sectionProgress(alignmentSections(alignment.operation_id), alignmentVisitedSections, alignment.operation_id).percent }}%)</span><progress :value="sectionProgress(alignmentSections(alignment.operation_id), alignmentVisitedSections, alignment.operation_id).reviewed" :max="alignmentSections(alignment.operation_id).length" :aria-label="`English review progress for alignment ${alignment.operation_id}`"></progress></div>
                <div class="subtitle-section-actions"><button class="secondary-button" type="button" :disabled="subtitleDraftSaving[`alignment-${alignment.operation_id}`]" @click="saveEnglishSubtitleDraft(alignment.operation_id)">{{ subtitleDraftSaving[`alignment-${alignment.operation_id}`] ? 'Saving…' : 'Save Changes' }}</button><button class="primary" type="button" :disabled="sectionProgress(alignmentSections(alignment.operation_id), alignmentVisitedSections, alignment.operation_id).reviewed < alignmentSections(alignment.operation_id).length || (isAlignmentDraftDirty(alignment.operation_id) && alignment.status !== 'partial') || subtitleDraftSaving[`alignment-${alignment.operation_id}`] || subtitleDraftSaving[`approve-alignment-${alignment.operation_id}`]" :title="sectionProgress(alignmentSections(alignment.operation_id), alignmentVisitedSections, alignment.operation_id).reviewed < alignmentSections(alignment.operation_id).length ? 'Review every section before approval.' : isAlignmentDraftDirty(alignment.operation_id) && alignment.status !== 'partial' ? 'Save your changes before approval.' : undefined" @click="approveEnglishSubtitle(alignment.operation_id)">{{ alignment.status === 'partial' ? 'Approve corrected English SRT' : alignment.approved ? 'Approve revised English SRT' : 'Approve English SRT' }}</button></div>
              </div>
              <p v-if="isAlignmentDraftDirty(alignment.operation_id)" class="subtitle-unsaved-note" role="status">Unsaved changes. They will remain in this workspace while you move between sections.</p>
              <div class="subtitle-cue-list"><article v-for="cue in currentSection(alignmentSections(alignment.operation_id), alignmentSectionIndexes, alignment.operation_id)?.cues || []" :key="cue.index" class="subtitle-cue-card"><small class="subtitle-cue-timing">Cue {{ cue.index }} · {{ cue.start }} → {{ cue.end }}</small><label class="sr-only" :for="`en-cue-${alignment.operation_id}-${cue.index}`">English subtitle cue {{ cue.index }}</label><textarea :id="`en-cue-${alignment.operation_id}-${cue.index}`" v-model="cue.text" class="subtitle-long-editor subtitle-cue-input" rows="3"></textarea></article></div>
            </div>
            <div v-else class="subtitle-operation-row"><label class="subtitle-fallback-label" :for="`en-srt-${alignment.operation_id}`">English SRT review draft</label><textarea :id="`en-srt-${alignment.operation_id}`" v-model="alignmentSrtDrafts[alignment.operation_id]" class="subtitle-long-editor" rows="18" aria-label="English SRT review draft"></textarea><div class="subtitle-actions"><button class="secondary-button" type="button" :disabled="subtitleDraftSaving[`alignment-${alignment.operation_id}`]" @click="saveEnglishSubtitleDraft(alignment.operation_id)">Save Changes</button><button class="primary" type="button" :disabled="isAlignmentDraftDirty(alignment.operation_id) && alignment.status !== 'partial'" @click="approveEnglishSubtitle(alignment.operation_id)">{{ alignment.status === 'partial' ? 'Approve corrected English SRT' : alignment.approved ? 'Approve revised English SRT' : 'Approve English SRT' }}</button></div></div>
          </template>
          <button v-if="alignment.approved && alignment.download_version_id && alignment.transcript_operation_id" class="secondary-button" type="button" :disabled="workflowBusy" @click="generateFilipinoTranslation(alignment.transcript_operation_id, alignment.operation_id, alignment.download_version_id)">Translate this approved English SRT into Filipino</button>
        </article>
      </section>

      <section class="lesson-list-panel subtitle-workflow-section">
        <div class="category-editor-heading"><div><h3>Filipino translation and subtitles</h3><p class="muted">Translation is based on an approved English transcript and only enabled after English subtitles are approved.</p></div></div>
        <button v-if="subtitleWorkflow.translations.some(item => item.approved)" class="secondary-button" type="button" @click="finalizeGeneratedSubtitle('fil')">Finalize Filipino Subtitle</button>
        <p v-if="!subtitleWorkflow.translations.length" class="category-empty-state">No Filipino translations have been queued.</p>
        <article v-for="translation in subtitleWorkflow.translations" :key="translation.operation_id" class="subtitle-operation-row">
          <div class="subtitle-operation-heading"><strong>Translation #{{ translation.operation_id }}</strong><span class="category-state" :class="translation.approved ? 'available' : translation.status === 'failed' || translation.source_current === false ? 'unavailable' : 'archived'">{{ translation.source_current === false ? 'Outdated English source' : translation.approved ? 'Approved' : translation.status === 'failed' ? 'Failed' : translation.draft_saved ? 'Draft' : translation.status === 'succeeded' ? 'Pending review' : translation.status }}</span></div>
          <small>Target language: {{ translation.target_language || 'Filipino (legacy target)' }} · Generation: {{ translation.generation_uuid || 'Legacy' }} · Source approved English SRT: {{ translation.source_english_version_uuid || translation.source_english_srt_version_id || 'Unavailable' }}</small>
          <p v-if="translation.error_message" class="student-error">{{ translation.error_message }}</p>
          <div v-if="translation.cue_editor_active" class="subtitle-operation-row">
            <p>Filipino cues use independent timing. Their initial timestamps are blank and must be reviewed against the lesson audio.</p>
            <SubtitleCueEditor v-if="subtitleWorkflow.generation && filipinoCueEditorOperation === translation.operation_id" :lesson-id="subtitleLesson.id" :lesson-title="subtitleLesson.title" :generation-uuid="subtitleWorkflow.generation.uuid" :language="'fil'" :operation-id="translation.operation_id" @close="closeFilipinoCueEditor" @aggregated="onFilipinoCueEditorAggregated" />
            <div v-else class="subtitle-actions">
              <button class="secondary-button" type="button" :disabled="translation.status !== 'succeeded' || translation.source_current === false" @click="filipinoCueEditorOperation = translation.operation_id">Open Filipino cue timing editor</button>
              <button v-if="translation.cue_aggregate_ready" class="primary" type="button" :disabled="translation.source_current === false || subtitleDraftSaving[`approve-translation-${translation.operation_id}`]" @click="approveFilipinoSubtitle(translation.operation_id)">{{ translation.approved ? 'Approve revised Filipino SRT' : 'Approve Filipino subtitles' }}</button>
              <span v-else class="category-state archived">Complete timing review before approval</span>
            </div>
          </div>
          <div v-if="!translation.cue_editor_active && translation.cue_timed && translation.status === 'succeeded' && translation.source_current !== false" class="subtitle-actions">
            <button class="primary" type="button" @click="openFilipinoReview(translation)">{{ filipinoReviewOperation === translation.operation_id ? 'Filipino review open' : 'Review / Edit Filipino Subtitles' }}</button>
            <button class="secondary-button" type="button" @click="filipinoCueEditorOperation = translation.operation_id">Start independent Filipino cue timing</button>
          </div>
          <p v-if="!translation.cue_editor_active && translation.status === 'succeeded' && translation.source_current !== false && !translation.cue_timed" class="muted">Independent cue timing is optional. This legacy translation has no synchronized Filipino SRT, so upload a timed SRT to review and approve it.</p>
          <p v-if="!translation.cue_editor_active && translation.status !== 'succeeded'" class="muted">Independent cue timing is unavailable until translation generation succeeds.</p>
          <p v-else-if="!translation.cue_editor_active && translation.source_current === false" class="muted">Independent cue timing is unavailable because this translation uses an older approved English SRT version.</p>
          <div v-if="!translation.cue_editor_active && translation.cues?.length && filipinoReviewOperation === translation.operation_id" class="subtitle-section-editor">
            <div class="subtitle-editor-toolbar">
              <div class="subtitle-editor-context"><strong>{{ subtitleLesson.title }} · Filipino subtitles</strong><small>{{ currentSection(translationSections(translation.operation_id), translationSectionIndexes, translation.operation_id)?.range }} · Section {{ (translationSectionIndexes[translation.operation_id] ?? 0) + 1 }} of {{ translationSections(translation.operation_id).length }}</small><span class="category-state" :class="translation.approved ? 'available' : 'archived'">{{ translation.approved ? 'Approved · revise' : 'Pending review' }}</span></div>
              <label class="subtitle-section-picker">Go to section<select :value="translationSectionIndexes[translation.operation_id] ?? 0" @change="navigateSection(translation.operation_id, translationSections(translation.operation_id), translationSectionIndexes, translationVisitedSections, $event)"><option v-for="(section, sectionIndex) in translationSections(translation.operation_id)" :key="section.key" :value="sectionIndex">Section {{ sectionIndex + 1 }} · {{ section.range }}</option></select></label>
              <div class="subtitle-section-navigation"><button type="button" class="secondary-button" :disabled="(translationSectionIndexes[translation.operation_id] ?? 0) <= 0" @click="navigateSection(translation.operation_id, translationSections(translation.operation_id), translationSectionIndexes, translationVisitedSections, (translationSectionIndexes[translation.operation_id] ?? 0) - 1)">Previous Section</button><button type="button" class="secondary-button" :disabled="(translationSectionIndexes[translation.operation_id] ?? 0) >= translationSections(translation.operation_id).length - 1" @click="navigateSection(translation.operation_id, translationSections(translation.operation_id), translationSectionIndexes, translationVisitedSections, (translationSectionIndexes[translation.operation_id] ?? 0) + 1)">Next Section</button></div>
              <div class="subtitle-section-progress"><span>Review progress · {{ sectionProgress(translationSections(translation.operation_id), translationVisitedSections, translation.operation_id).reviewed }}/{{ translationSections(translation.operation_id).length }} sections ({{ sectionProgress(translationSections(translation.operation_id), translationVisitedSections, translation.operation_id).percent }}%)</span><progress :value="sectionProgress(translationSections(translation.operation_id), translationVisitedSections, translation.operation_id).reviewed" :max="translationSections(translation.operation_id).length" :aria-label="`Filipino review progress for translation ${translation.operation_id}`"></progress></div>
              <div class="subtitle-section-actions"><button class="secondary-button" type="button" :disabled="translation.status !== 'succeeded' || translation.source_current === false || subtitleDraftSaving[`translation-${translation.operation_id}`]" @click="saveFilipinoTranslation(translation.operation_id)">{{ subtitleDraftSaving[`translation-${translation.operation_id}`] ? 'Saving…' : 'Save Changes' }}</button><button class="primary" type="button" :disabled="translation.status !== 'succeeded' || translation.source_current === false || (translation.cues?.length && sectionProgress(translationSections(translation.operation_id), translationVisitedSections, translation.operation_id).reviewed < translationSections(translation.operation_id).length) || subtitleDraftSaving[`approve-translation-${translation.operation_id}`]" :title="translation.source_current === false ? 'This translation is tied to an older English approval.' : translation.cues?.length && sectionProgress(translationSections(translation.operation_id), translationVisitedSections, translation.operation_id).reviewed < translationSections(translation.operation_id).length ? 'Review every section before approval.' : undefined" @click="approveFilipinoSubtitle(translation.operation_id)">{{ translation.approved ? 'Approve revised Filipino SRT' : 'Approve Filipino subtitles' }}</button></div>
            </div>
            <div class="subtitle-cue-list filipino-cue-review"><article v-for="cue in currentSection(translationSections(translation.operation_id), translationSectionIndexes, translation.operation_id)?.cues || []" :key="cue.index" class="filipino-cue-row subtitle-cue-card"><small class="subtitle-cue-timing">Cue {{ cue.index }} · {{ cue.start }} → {{ cue.end }}</small><div class="filipino-source-text"><strong>English source</strong><p>{{ sourceEnglishText(translation.operation_id, cue.index) }}</p></div><label class="filipino-translation-label" :for="`fil-cue-${translation.operation_id}-${cue.index}`">Filipino translation</label><textarea :id="`fil-cue-${translation.operation_id}-${cue.index}`" :value="translationCueDrafts[translation.operation_id][translationCuePosition(translation.operation_id, cue.index)]?.text" :disabled="translation.status !== 'succeeded'" rows="4" class="subtitle-long-editor subtitle-cue-input" :aria-label="`Filipino cue ${cue.index}`" @input="updateTranslationCue(translation.operation_id, cue.index, $event)"></textarea></article></div>
          </div>
          <textarea v-if="!translation.cue_editor_active && !translation.cues?.length && translation.status === 'succeeded'" v-model="translationDrafts[translation.operation_id]" class="subtitle-long-editor filipino-legacy-editor" :disabled="translation.status !== 'succeeded'" rows="12" aria-label="Filipino translation draft"></textarea>
          <div v-if="!translation.cues?.length" class="subtitle-actions subtitle-persistent-actions"><button class="secondary-button" type="button" :disabled="translation.status !== 'succeeded' || subtitleDraftSaving[`translation-${translation.operation_id}`]" @click="saveFilipinoTranslation(translation.operation_id)">{{ subtitleDraftSaving[`translation-${translation.operation_id}`] ? 'Saving…' : 'Save Changes' }}</button><button class="secondary-button" type="button" :disabled="translation.status !== 'succeeded'" @click="approveFilipinoSubtitle(translation.operation_id)">{{ translation.approved ? 'Approve revised Filipino SRT' : 'Approve Filipino subtitles' }}</button></div>
          <div v-if="!translation.cue_editor_active" class="subtitle-actions"><label>Optional timed Filipino SRT override<input type="file" accept=".srt,application/x-subrip,text/plain" :aria-label="`Filipino SRT for translation ${translation.operation_id}`" @change="chooseSubtitleFile(translation.operation_id, $event)"></label></div>
          <p v-if="isTranslationDraftDirty(translation.operation_id)" class="subtitle-unsaved-note" role="status">Unsaved changes. They will remain in this workspace while you move between sections.</p>
          <small v-if="!translation.cue_editor_active && translation.cue_timed">Cue order and timestamps are inherited from the exact approved English SRT version.</small>
          <small v-else-if="!translation.cue_editor_active">Legacy text-only translations require a timed SRT upload before approval.</small>
        </article>
      </section>
      </details>
      <section class="lesson-list-panel subtitle-workflow-section">
        <h3>Subtitle Display Options</h3><p class="muted">Choose which approved subtitle languages students can use in the lesson video player.</p>
        <div class="subtitle-actions"><button v-if="subtitleVersions.some(item => item.language === 'en' && item.is_current)" class="secondary-button" type="button" @click="finalizeGeneratedSubtitle('en')">Finalize Approved English Subtitle</button><button v-if="subtitleVersions.some(item => item.language === 'fil' && item.is_current)" class="secondary-button" type="button" @click="finalizeGeneratedSubtitle('fil')">Finalize Approved Filipino Subtitle</button></div>
        <div v-for="track in uploadedTracks.filter(item => item.approval_status === 'approved')" :key="'display-'+track.id" class="subtitle-operation-row"><strong>{{ track.label }}</strong><span>{{ track.source_type === 'uploaded' ? 'Uploaded' : 'AI-generated' }} · Approved and final · {{ track.student_enabled ? 'Enabled' : 'Disabled' }}{{ track.is_default ? ' · Default' : '' }}</span><div class="subtitle-actions"><button class="secondary-button" type="button" @click="saveTrackSetting(track, !track.student_enabled)">{{ track.student_enabled ? 'Disable Subtitle' : 'Enable for Student Playback' }}</button><button v-if="track.student_enabled" class="secondary-button" type="button" @click="saveTrackSetting(track, true, true)">Set as Default</button></div></div>
        <p v-if="!uploadedTracks.some(item => item.approval_status === 'approved')" class="category-empty-state">No approved final uploaded tracks are available yet.</p>
      </section>

      <section class="lesson-list-panel subtitle-workflow-section">
        <div class="category-editor-heading"><div><h3>Approved subtitle downloads</h3><p class="muted">Each link downloads the exact approved version.</p></div></div>
        <div v-for="language in ['en', 'fil']" :key="language" class="approved-subtitle-language">
          <strong>{{ language === 'en' ? 'English .SRT' : 'Filipino .SRT' }}</strong>
          <a v-for="version in subtitleVersions.filter(item => item.language === language)" :key="version.version_id" :href="version.download_url" class="text-link">Download {{ version.is_current ? 'current approved' : 'approved' }} version{{ version.approved_at ? ` · ${new Date(version.approved_at).toLocaleDateString()}` : '' }}</a>
          <span v-if="!subtitleVersions.some(item => item.language === language)" class="category-state unavailable">Not approved</span>
        </div>
        <small>Subtitle downloads are available only to authorized admins.</small>
      </section>
    </template>
  </div>
  <div v-else class="admin-lessons-page">
    <section class="lesson-editor-panel">
      <div class="category-editor-heading"><div><p class="eyebrow">VIDEO LIBRARY</p><h2>{{ editing ? 'Edit lesson' : 'Add lesson' }}</h2></div><button v-if="editing" class="secondary-button" type="button" @click="resetForm">Cancel</button></div>
      <AdminLessonMilestone />
      <form class="lesson-editor-form" @submit.prevent="save">
        <label>Category<select v-model="form.category_id" required><option value="" disabled>Select category</option><option v-for="category in categories.filter(item => !item.deleted_at)" :key="category.id" :value="String(category.id)">{{ category.name }}</option></select></label>
        <label>Title<input v-model.trim="form.title" maxlength="180" required placeholder="Lesson title"></label>
        <label>Video Upload<input :key="uploadInputKey" type="file" accept="video/mp4,video/quicktime,video/webm,video/x-m4v,video/x-msvideo,.mp4,.mov,.webm,.m4v,.avi" :disabled="uploading" @change="chooseVideo"><small>MP4, MOV, WebM, M4V, or AVI · up to 1000 MB{{ editing ? ' · leave empty to keep the current video' : '' }}</small></label>
        <label>Lesson thumbnail<input type="file" accept="image/jpeg,image/png,image/webp" @change="chooseThumbnail"><small>JPG, PNG, or WebP · up to 5 MB</small></label><div v-if="thumbnailPreview" class="catalog-image-preview"><img :src="thumbnailPreview" alt="Lesson thumbnail preview"><button type="button" class="secondary-button" @click="clearThumbnail">Remove thumbnail</button></div>
        <label>Description <span class="optional-label">Optional</span><textarea v-model.trim="form.description" rows="3" placeholder="What will students learn?"></textarea></label>
        <div class="lesson-editor-row"><label>Duration in seconds<input v-model="form.duration_seconds" type="number" min="1" step="1" placeholder="Required to publish"></label><label>Position<input v-model="form.sort_order" type="number" min="0" step="1" placeholder="Auto assigned"></label></div>
        <label>Required Watch Percentage<input v-model="form.required_watch_percentage" type="number" min="1" max="100" step="1" required><small>Students must watch this percentage of the lesson. Default: 50%.</small></label>
        <label class="lesson-publish-toggle"><input v-model="form.is_published" type="checkbox"><span><strong>Published</strong><small>Published lessons are visible to students.</small></span></label>
        <div v-if="uploading" class="lesson-upload-progress" role="status" aria-live="polite"><span>{{ uploadPercent === null ? 'Uploading video…' : `Uploading video · ${uploadPercent}%` }}</span><progress aria-label="Video upload progress" max="100" :value="uploadPercent === null ? undefined : uploadPercent"></progress></div>
        <p v-if="error" class="student-error" role="alert">{{ error }}</p><p v-if="notice" class="category-notice" role="status">{{ notice }}</p>
        <div class="category-form-actions"><button class="primary" :disabled="saving || uploading || !categories.some(category => !category.deleted_at)">{{ uploading ? 'Uploading…' : saving ? 'Saving…' : editing ? 'Save changes' : 'Add lesson' }}</button></div>
      </form>
    </section>
    <section class="lesson-list-panel">
      <div class="category-editor-heading"><div><p class="eyebrow">CURRICULUM</p><h2>Lessons <span class="category-total">{{ total }}</span></h2></div></div>
      <div class="lesson-filters"><label>Search lessons<input v-model="search" type="search" placeholder="Search by title" @input="searchChanged"></label><label>Category<select v-model="categoryId" @change="onFilter"><option value="">All categories</option><option v-for="category in categories" :key="category.id" :value="String(category.id)">{{ category.name }}{{ category.deleted_at ? ' (Archived)' : '' }}</option></select></label><label>Status<select v-model="status" @change="onFilter"><option value="all">All lessons</option><option value="published">Published</option><option value="draft">Draft</option><option value="archived">Archived</option></select></label></div>
      <div v-if="loading" class="category-empty-state">Loading lessons…</div><div v-else-if="!lessons.length" class="category-empty-state">No lessons match these filters.</div>
      <div v-else class="managed-lesson-list"><article v-for="lesson in lessons" :key="lesson.id" class="managed-lesson-card" :class="{ 'is-archived': !!lesson.deleted_at }"><img v-if="lesson.thumbnail_url" class="admin-lesson-thumb" :src="lesson.thumbnail_url" :alt="`${lesson.title} thumbnail`"><div v-else class="admin-lesson-thumb fallback">▶</div><div class="managed-lesson-copy"><div class="managed-lesson-heading"><h3>{{ lesson.title }}</h3><span class="category-state" :class="lesson.deleted_at ? 'archived' : lesson.is_published ? 'available' : 'unavailable'">{{ lesson.deleted_at ? 'Archived' : lesson.is_published ? 'Published' : 'Draft' }}</span></div><p>{{ lesson.category?.name || 'Archived category' }} <span>·</span> Order {{ lesson.sort_order }} <span>·</span> {{ lesson.duration_seconds ? `${Math.floor(lesson.duration_seconds / 60)}:${String(lesson.duration_seconds % 60).padStart(2, '0')}` : 'Duration not set' }} <span>·</span> {{ lesson.progress_count }} progress records <span>·</span> Required watch {{ lesson.required_watch_percentage ?? 50 }}%</p></div><div class="managed-lesson-actions"><template v-if="!lesson.deleted_at"><button v-if="status === 'all'" class="category-action" :aria-label="`Move ${lesson.title} up`" @click="move(lesson, 'up')">↑</button><button v-if="status === 'all'" class="category-action" :aria-label="`Move ${lesson.title} down`" @click="move(lesson, 'down')">↓</button><button class="category-action" :aria-label="`Edit ${lesson.title}`" @click="edit(lesson)">Edit</button><button class="category-action" :aria-label="`Manage subtitles for ${lesson.title}`" @click="openSubtitleWorkspace(lesson)">Subtitles</button><button class="category-action archive" :aria-label="`Archive ${lesson.title}`" @click="archive(lesson)">Archive</button></template><button v-else class="category-action restore" :aria-label="`Restore ${lesson.title}`" @click="restore(lesson)">Restore</button></div></article></div>
      <div class="lesson-pagination"><span>{{ total }} lessons · {{ total ? (page-1)*perPage+1 : 0 }}–{{ Math.min(page*perPage,total) }} shown</span><label>Rows <select v-model.number="perPage" @change="page=1;load()"><option :value="25">25</option><option :value="50">50</option><option :value="100">100</option><option :value="500">500</option></select></label><button class="secondary-button" :disabled="page <= 1" @click="page--; load()">Previous</button><span>Page {{ page }} of {{ lastPage }}</span><button class="secondary-button" :disabled="page >= lastPage" @click="page++; load()">Next</button></div>
    </section>
  </div>
</template>
