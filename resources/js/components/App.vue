<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { BookOpen, ChartNoAxesColumnIncreasing, Check, ChevronRight, CirclePlay, ClipboardCheck, Clock3, FileText, FolderTree, GraduationCap, House, LayoutDashboard, LogOut, Menu, Play, Settings, UserRound, UsersRound, Video, X, Upload } from '@lucide/vue';
import AdminDashboard from './AdminDashboard.vue';
import AdminAccessLog from './AdminAccessLog.vue';
import AdminStudents from './AdminStudents.vue';
import AdminCategories from './AdminCategories.vue';
import AdminLessons from './AdminLessons.vue';
import AdminZoom from './AdminZoom.vue';
import AdminProgress from './AdminProgress.vue';
import AdminRealizations from './AdminRealizations.vue';
import AdminReports from './AdminReports.vue';
import AdminSettings from './AdminSettings.vue';
import StudentProfile from './StudentProfile.vue';
import ReferralWorkspace from './ReferralWorkspace.vue';
import StudentZoom from './StudentZoom.vue';
import PublicLanding from './PublicLanding.vue';
import AdminBulkUsers from './AdminBulkUsers.vue';
import AdminAccounts from './AdminAccounts.vue';
import PromotionWorkspace from './PromotionWorkspace.vue';
import MemberDashboard from './MemberDashboard.vue';
import { acknowledgeLocalProgress, markLocalConflict, pendingLocalProgress, readLocalProgress, saveLocalProgress, type OfflineLessonProgress } from '../services/offlineLessonProgress';

type User = { id: number; name: string; email: string; is_learner: boolean; role: 'admin' | 'super_admin' | 'student' | 'member'; promotion_access?: boolean; serial_no?: string|null; must_change_password?: boolean; dashboard_url?: string; country?: string|null; address?: string|null; phone_country_code?: string|null; phone_number?: string|null };
type Branding = { brand_name: string; brand_description: string; colors: { primary: string; secondary: string; accent: string; background: string; text: string }; logo_url: string | null; hero_image_url?: string; daily_verse_text?: string; daily_verse_reference?: string };
type LessonProgress = { last_position_seconds: number; furthest_position_seconds?: number; watched_seconds: number; progress_percentage: number; is_completed: boolean; last_watched_at: string | null; verified_watched_intervals?: Array<[number, number]>; unverified_watched_intervals?: Array<[number, number]>; sync_revision?: number };
type SubtitleTrack = { language: string; label: string; url: string; default?: boolean };
type Lesson = { id: number; title: string; description?: string; thumbnail_url?: string | null; video_stream_url?: string | null; subtitle_tracks?: SubtitleTrack[]; has_video?: boolean; duration_seconds?: number; required_watch_percentage?: number; offline_watched_intervals?: Array<[number, number]>; sort_order: number; is_unlocked: boolean; realization_submitted: boolean; realization_text?: string|null; realization_questions?: string|null; progress: LessonProgress | null };
type LessonMilestone = { lesson_title: string; message: string; image_url: string | null; scheduled_at: string; response_submitted: boolean; response: string | null; join_url: string | null };
type Category = { id: number; name: string; description?: string; thumbnail_url?: string | null; background_color?: string | null; total_lessons: number; completed_lessons: number; progress_percentage: number; lessons: Lesson[] };
type AdminDashboard = {
  referral: { serial_no: string | null; referral_url: string } | null;
  total_students: number;
  active_students: number;
  total_lessons: number;
  completed_lessons: number;
  transfer_eligible_students: number;
  students_by_category: { data: { id: number; name: string; is_active: boolean; is_archived: boolean; students_count: number }[]; current_page: number; last_page: number; total: number; per_page:number };
  recent_activity: { student_name: string; lesson_title: string; category_name: string | null; last_watched_at: string; is_completed: boolean }[];
};
type AdminSection = 'dashboard' | 'students' | 'users' | 'accounts' | 'categories' | 'lessons' | 'zoom' | 'progress' | 'realizations' | 'reports' | 'access-log' | 'settings';
const adminNavigation = [
  { section: 'dashboard', label: 'Dashboard', icon: LayoutDashboard, description: 'Your administration workspace.' },
  { section: 'students', label: 'Students', icon: UsersRound, description: 'Search, review student records, and manage pace groups.' },
  { section: 'users', label: 'Bulk user upload', icon: Upload, description: 'Review and import accounts from CSV or Excel.' },
  { section: 'accounts', label: 'Admin and Member accounts', icon: UsersRound, description: 'Search accounts, copy referral links, and manage password resets.' },
  { section: 'categories', label: 'Categories', icon: FolderTree, description: 'The protected category management API is ready for its admin interface.' },
  { section: 'lessons', label: 'Lessons', icon: CirclePlay, description: 'Manage video lessons, publishing, and category order.' },
  { section: 'zoom', label: 'Batch and Zoom', icon: Video, description: 'Configure Zoom integration and manage student links.' },
  { section: 'progress', label: 'Progress', icon: ChartNoAxesColumnIncreasing, description: 'Review verified student learning activity and history.' },
  { section: 'realizations', label: 'Realizations', icon: ClipboardCheck, description: 'Review student lesson realizations and learning context.' },
  { section: 'reports', label: 'Reports', icon: FileText, description: 'Review lesson completion, category progress, realizations, and transfers.' },
  { section: 'access-log', label: 'User Access Log', icon: Clock3, description: 'Review account sign-in activity and failed login attempts.' },
  { section: 'settings', label: 'Settings', icon: Settings, description: 'Manage branding and AI provider integrations.' },
] as const;
function getAdminSection(): AdminSection {
  const requested = location.pathname.split('/').filter(Boolean)[1] as AdminSection | undefined;
  return adminNavigation.some(item => item.section === requested) ? requested! : 'dashboard';
}
async function openEnrollmentForm() { studentPage.value = 'profile'; await nextTick(); document.getElementById('profile-enrollment-title')?.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
const csrf = () => document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content || '';
const defaultBranding: Branding = { brand_name: 'Learnwell', brand_description: 'Learn at your own pace.', logo_url: null, colors: { primary: '#087E9B', secondary: '#126B52', accent: '#855F18', background: '#F7FAFC', text: '#17212B' } };
const branding = ref<Branding>({ ...defaultBranding, colors: { ...defaultBranding.colors } });
const studentPage = ref<'home' | 'profile' | 'zoom' | 'referral'>('home');
const enrollment = ref<{eligible:boolean;requirement_enabled:boolean;category_name:string|null;lesson_number:number;status:string;revision_reason:string|null}>({eligible:false,requirement_enabled:false,category_name:null,lesson_number:0,status:'not_started',revision_reason:null});
const milestone = ref<LessonMilestone | null>(null), milestoneOpen = ref(false), milestoneDraft = ref(''), milestoneSaving = ref(false), milestoneError = ref('');
const user = ref<User | null>(null), categories = ref<Category[]>([]), learningLoaded = ref(false), learningLoadFailed = ref(false), loading = ref(true), authenticating = ref(false), registrationRecovery = ref(false), error = ref(''), notice = ref(''), playbackError = ref(''), navigationNotice = ref(''), autoplayBlocked = ref(false), replayRequired = ref(false), selected = ref<Lesson | null>(null), navOpen = ref(false), loginMode = ref(location.pathname !== '/register'), resetMode = ref(false), lessonPages = ref<Record<number, number>>({}), realizationText = ref(''), realizationQuestion = ref(''), realizationNotice = ref(''), realizationError = ref(''), realizationSaving = ref(false);
const lessonVideo = ref<HTMLVideoElement | null>(null);
const videoBuffering = ref(false), videoMediaError = ref('');
let videoLoadTimer: ReturnType<typeof setTimeout> | null = null;
let pendingVideoPlayLessonId: number | null = null;
let pendingResumePosition: { lessonId: number; seconds: number } | null = null;
const closingVideos = new WeakSet<HTMLVideoElement>();
const selectedSubtitleLanguage = ref<string>('off');
const lastSelectedSubtitleLanguage = ref<string>('en');
function synchronizeSubtitleSelection() {
  const tracks = Array.from(lessonVideo.value?.textTracks ?? []);
  const showing = tracks.find(track => track.mode === 'showing');
  const element = showing ? Array.from(lessonVideo.value?.querySelectorAll<HTMLTrackElement>('track[kind="subtitles"]') ?? []).find(item => item.track === showing) : undefined;
  selectedSubtitleLanguage.value = element?.getAttribute('src') || 'off';
  if (element) lastSelectedSubtitleLanguage.value = element.getAttribute('src') || 'off';
  for (const track of tracks) {
    if (track !== showing && track.mode !== 'hidden') track.mode = 'hidden';
  }
}
watch(lessonVideo, (video, previous) => {
  previous?.textTracks.removeEventListener('change', synchronizeSubtitleSelection);
  video?.textTracks.addEventListener('change', synchronizeSubtitleSelection);
});
const isPublicLanding = computed(() => location.pathname === '/' && !location.search.includes('auth=') && !resetToken.value);
const adminSection = ref<AdminSection>(getAdminSection());
const memberSection = ref<'dashboard' | 'realizations' | 'reports' | 'student-view' | 'learning'>((location.pathname.split('/')[2] as any) || 'dashboard');
const isLearnerWorkspace = computed(() => Boolean(user.value?.is_learner && (user.value.role === 'student' || (user.value.role === 'member' && memberSection.value === 'learning'))));
const promotionWorkspaceOpen = ref(location.pathname === '/promotion');
const firstPasswordRequired = computed(() => Boolean(user.value?.must_change_password));
const lessonView = ref<'grid' | 'list'>('grid');
const activeAdminPage = computed(() => adminNavigation.find(item => item.section === adminSection.value) ?? adminNavigation[0]);
const adminDashboard = ref<AdminDashboard | null>(null), dashboardLoading = ref(false), dashboardError = ref('');
async function loadDashboard(categoryPage = 1, pageSize = 25) {
  dashboardLoading.value = true; dashboardError.value = '';
  const controller = new AbortController(); const timeout = setTimeout(() => controller.abort(), 25000);
  try { adminDashboard.value = await api(`/api/admin/dashboard?page=${categoryPage}&per_page=${pageSize}`, { signal: controller.signal }); }
  catch (e) { dashboardError.value = (e as Error).message; }
  finally { clearTimeout(timeout); dashboardLoading.value = false; }
}
const resetToken = ref(location.pathname.startsWith('/reset-password/') ? decodeURIComponent(location.pathname.split('/').pop() || '') : '');
const resetEmail = ref(new URLSearchParams(location.search).get('email') || '');
const totalLessons = computed(() => categories.value.reduce((n, c) => n + c.total_lessons, 0));
const completeLessons = computed(() => categories.value.reduce((n, c) => n + c.completed_lessons, 0));
const overall = computed(() => totalLessons.value ? Math.round(completeLessons.value / totalLessons.value * 100) : 0);
const allLessons = computed(() => categories.value.flatMap(category => category.lessons));
const lessonsPerPage = 4;
const lessonPageCount = (category: Category) => Math.max(1, Math.ceil(category.lessons.length / lessonsPerPage));
function colorLuminance(hex: string) {
  const values = [1, 3, 5].map(index => parseInt(hex.slice(index, index + 2), 16) / 255).map(value => value <= .04045 ? value / 12.92 : ((value + .055) / 1.055) ** 2.4);
  return .2126 * values[0] + .7152 * values[1] + .0722 * values[2];
}
function applyBranding(value: Branding) {
  branding.value = value;
  const root = document.documentElement.style;
  root.setProperty('--brand-blue', value.colors.primary);
  root.setProperty('--growth-green', value.colors.secondary);
  root.setProperty('--sky-blue', value.colors.accent);
  root.setProperty('--canvas', value.colors.background);
  root.setProperty('--text-primary', value.colors.text);
  root.setProperty('--link-ink', 'color-mix(in srgb, ' + value.colors.primary + ' 78%, black)');
  root.setProperty('--success-ink', 'color-mix(in srgb, ' + value.colors.secondary + ' 78%, black)');
  root.setProperty('--ink', (1.05 / (colorLuminance(value.colors.accent) + .05)) >= ((colorLuminance(value.colors.accent) + .05) / .05) ? '#FFFFFF' : '#000000');
  root.setProperty('--blue-tint', 'color-mix(in srgb, ' + value.colors.primary + ' 6%, white)');
  root.setProperty('--green-tint', 'color-mix(in srgb, ' + value.colors.secondary + ' 6%, white)');
  root.setProperty('--focus-ring', '0 0 0 3px color-mix(in srgb, ' + value.colors.primary + ' 35%, transparent)');
  root.setProperty('--action-ink', (1.05 / (colorLuminance(value.colors.primary) + .05)) >= ((colorLuminance(value.colors.primary) + .05) / .05) ? '#FFFFFF' : '#000000');
  document.title = value.brand_name;
}
async function loadBranding(value?: Branding) {
  if (value) { applyBranding(value); return; }
  try {
    const response = await fetch('/api/branding', { headers: { Accept: 'application/json' } });
    if (response.ok) applyBranding((await response.json()).branding);
  } catch { /* Default branding remains available offline. */ }
}
const unfinishedLessons = computed(() => allLessons.value.filter(lesson => lesson.is_unlocked && (!lesson.progress?.is_completed || !lesson.realization_submitted)));
const continueLesson = computed(() => [...unfinishedLessons.value]
  .filter(lesson => lesson.progress?.last_watched_at)
  .sort((a, b) => Date.parse(b.progress!.last_watched_at!) - Date.parse(a.progress!.last_watched_at!))[0] ?? unfinishedLessons.value[0] ?? null);
const selectedLessonIndex = computed(() => allLessons.value.findIndex(lesson => lesson.id === selected.value?.id));
const previousLesson = computed(() => selectedLessonIndex.value > 0 ? allLessons.value.slice(0, selectedLessonIndex.value).reverse().find(lesson => lesson.is_unlocked) ?? null : null);
const nextLessonCandidate = computed(() => selectedLessonIndex.value >= 0 ? allLessons.value[selectedLessonIndex.value + 1] ?? null : null);
const nextLesson = computed(() => nextLessonCandidate.value?.is_unlocked ? nextLessonCandidate.value : null);
type PlaybackUpdate = { lessonId: number; positionSeconds: number; isPlaying: boolean };
const lastSyncOutcome = ref<{ updateId: string; status: string; positionAccepted: boolean } | null>(null);
let autoplayOnLoad = false;
let closingLessonModal = false;
let playbackQueue: Promise<LessonProgress | null> = Promise.resolve(null);
let lastReportedSecond = -1;
let playbackToken: string | null = null;
let playbackExpiresAt = 0;
let playbackRenewalTimer: ReturnType<typeof setTimeout> | null = null;
const playbackInitializing = ref(false);
const connectionState = ref<'checking' | 'good' | 'slow' | 'offline' | 'backend' | 'auth'>('checking');
const syncNotice = ref('');
let connectionFailures = 0, slowResponses = 0, lastCapture: { lessonId: number; position: number; at: number } | null = null;
let syncInProgress = false;
let syncRetryCount = 0, syncRetryTimer: number | null = null;
async function api(url: string, init: RequestInit = {}) {
  const res = await fetch(url, { credentials: 'same-origin', ...init, headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf(), ...init.headers } });
  const body = await res.json().catch(() => ({})); if (!res.ok) throw Object.assign(new Error(body.message || Object.values(body.errors || {}).flat()[0] as string || 'Something went wrong.'), { status: res.status }); return body;
}
function redirectForRole(account: User, destination?: string) {
  if (account.must_change_password) { history.replaceState({}, '', '/change-password'); return; }
  if (destination) history.replaceState({}, '', destination);
  if (['admin', 'super_admin'].includes(account.role)) {
    if (['/login', '/register', '/'].includes(location.pathname)) history.replaceState({}, '', '/admin/dashboard');
    adminSection.value = getAdminSection();
  } else if (account.role === 'member') {
    if (!location.pathname.startsWith('/member') && location.pathname !== '/promotion') { memberSection.value = 'dashboard'; history.replaceState({}, '', '/member/dashboard'); }
  } else if (account.role === 'student' && ['/login', '/register'].includes(location.pathname)) {
    studentPage.value = 'home';
    history.replaceState({}, '', '/');
  }
}
async function load(knownUser?: User) {
    loading.value = true;
    error.value = '';
    learningLoadFailed.value = false;
    let sessionConfirmed = Boolean(knownUser);
    const controller = new AbortController(); const timeout = setTimeout(() => controller.abort(), 25000);
    try {
        if (knownUser) user.value = knownUser;
        else { const response = await api('/api/me', { signal: controller.signal }); user.value = response.user; }
        sessionConfirmed = true;
        if (user.value) redirectForRole(user.value);

        if (isLearnerWorkspace.value) { const learning = await api(user.value?.role === 'member' ? '/api/member/learning' : '/api/learning', { signal: controller.signal }); if (!Array.isArray(learning.categories)) throw new Error('The learning service returned an invalid course list. Refresh and try again.'); categories.value = learning.categories; learningLoaded.value = true; enrollment.value = learning.enrollment; milestone.value = learning.milestone; milestoneOpen.value = Boolean(milestone.value && !milestone.value.response_submitted); restoreLocalResume(user.value!.id); void checkConnection(); void syncPendingProgress(user.value!.id); const current = continueLesson.value; if (current) { const category = learning.categories.find((item: Category) => item.lessons.some((lesson: Lesson) => lesson.id === current.id)); if (category) lessonPages.value[category.id] = Math.floor(category.lessons.findIndex((lesson: Lesson) => lesson.id === current.id) / lessonsPerPage); } }
        if (user.value?.role === 'member' && memberSection.value === 'student-view') { const learning = await api('/api/member/student-view', { signal: controller.signal }); categories.value = learning.categories; }
        if (user.value?.must_change_password) history.replaceState({}, '', '/change-password');
        else if (!isLearnerWorkspace.value) categories.value = [];
        if (user.value && ['admin', 'super_admin'].includes(user.value.role)) {
            adminSection.value = getAdminSection();
            if (adminSection.value === 'dashboard') {
                await loadDashboard();
            }
        }
    } catch (caught) {
        if (!sessionConfirmed) { user.value = null; categories.value = []; }
        else {
            error.value = (caught as Error).message || 'Dashboard information could not be loaded.';
            if (isLearnerWorkspace.value) learningLoadFailed.value = true;
        }
    } finally {
        clearTimeout(timeout);
        loading.value = false;
    }
}
async function updateFirstPassword(event: Event) {
  const data = Object.fromEntries(new FormData(event.target as HTMLFormElement)); error.value = '';
  try { await api('/api/profile/first-password', { method: 'PUT', body: JSON.stringify(data) }); await load(); if (user.value?.role === 'member') { memberSection.value = 'dashboard'; history.replaceState({}, '', '/member/dashboard'); } else if (user.value?.role === 'admin' || user.value?.role === 'super_admin') history.replaceState({}, '', '/admin/dashboard'); else history.replaceState({}, '', '/'); }
  catch (caught) { error.value = (caught as Error).message; }
}
async function navigateMember(section: 'dashboard' | 'realizations' | 'reports' | 'student-view' | 'learning') { memberSection.value = section; navOpen.value = false; history.pushState({}, '', `/member/${section}`); if (section === 'student-view' || (section === 'learning' && !learningLoaded.value)) { loading.value = true; try { const learning = await api(section === 'learning' ? '/api/member/learning' : '/api/member/student-view'); categories.value = learning.categories; learningLoaded.value = section === 'learning'; enrollment.value = learning.enrollment; milestone.value = learning.milestone; } catch (caught) { error.value = (caught as Error).message; } finally { loading.value = false; } } }
async function authenticate(e: Event) {
  if (authenticating.value) return;
  const data = Object.fromEntries(new FormData(e.target as HTMLFormElement)); error.value = '';
  if (!loginMode.value) data.referral_code = new URLSearchParams(location.search).get('ref') || '';
  if (loginMode.value) data.remember = '1';
  authenticating.value = true; registrationRecovery.value = false;
  const controller = new AbortController(); const timeout = setTimeout(() => controller.abort(), 30000);
  try {
    const response = await api(loginMode.value ? '/login' : '/register', { method: 'POST', body: JSON.stringify(data), signal: controller.signal });
    clearTimeout(timeout);
    user.value = response.user;
    redirectForRole(response.user, response.redirect);
    await load(response.user);
  } catch (caught) {
    const failure = caught as Error;
    if (!loginMode.value && (failure.name === 'AbortError' || failure instanceof TypeError)) {
      registrationRecovery.value = true;
      error.value = 'We could not confirm whether registration finished. If your account was created, sign in or reset your password; retrying will not create a duplicate.';
    } else error.value = failure.message;
  } finally { clearTimeout(timeout); authenticating.value = false; }
}
async function requestReset(e: Event) {
  const data = Object.fromEntries(new FormData(e.target as HTMLFormElement)); error.value = '';
  try { const result = await api('/forgot-password', { method: 'POST', body: JSON.stringify(data) }); notice.value = result.message; } catch (e) { error.value = (e as Error).message; }
}
async function submitReset(e: Event) {
  const data = Object.fromEntries(new FormData(e.target as HTMLFormElement)); error.value = '';
  try { await api('/reset-password', { method: 'POST', body: JSON.stringify({ ...data, token: resetToken.value }) }); history.replaceState({}, '', '/'); resetToken.value = ''; loginMode.value = true; notice.value = 'Password updated. Sign in with your new password.'; } catch (e) { error.value = (e as Error).message; }
}
async function signOut() {
  const wasAdmin = user.value ? ['admin', 'super_admin'].includes(user.value.role) : false;
  await api('/logout', { method: 'POST' });
  user.value = null;
  categories.value = [];
  studentPage.value = 'home';
  if (wasAdmin && location.pathname.startsWith('/admin')) {
    history.replaceState({}, '', '/');
    adminSection.value = 'dashboard';
  }
}
function restoreLocalResume(studentId: number) {
  for (const lesson of allLessons.value) {
    void readLocalProgress(studentId, lesson.id).then(local => {
      if (!local) return;
      if (local.offlineWatchedIntervals?.length) lesson.offline_watched_intervals = local.offlineWatchedIntervals;
      if (local.pending && !lesson.progress?.is_completed && local.updatedAt > Date.parse(lesson.progress?.last_watched_at || '')) {
        lesson.progress = { ...(lesson.progress || { watched_seconds: 0, progress_percentage: 0, is_completed: false, last_watched_at: null }), last_position_seconds: local.positionSeconds, last_watched_at: new Date(local.updatedAt).toISOString() };
      }
    }).catch(() => { syncNotice.value = 'Your online progress is still available.'; });
  }
}
async function watchLesson(lesson: Lesson, autoplay = true) {
  if (!lesson.is_unlocked) return;
  clearVideoLoadWarning();
  const priorSession = playbackToken;
  const priorLessonId = selected.value?.id;
  const priorVideo = lessonVideo.value;
  priorVideo?.pause();
  if (priorVideo && priorLessonId && isLearnerWorkspace.value) {
    void saveLocalProgress({ studentId: user.value!.id, lessonId: priorLessonId, durationSeconds: Math.floor(priorVideo.duration || 0), positionSeconds: Math.floor(priorVideo.currentTime), watchedIntervals: [], baseRevision: selected.value?.progress?.sync_revision || 0 }).catch(() => { syncNotice.value = 'Your latest position could not be saved on this device.'; });
  }
  clearPlaybackRenewal();
  playbackToken = null;
  playbackExpiresAt = 0;
  if (priorSession && priorLessonId && isLearnerWorkspace.value) void api(`/api/lessons/${priorLessonId}/playback-session/revoke`, { method: 'POST', body: JSON.stringify({ playback_token: priorSession }) }).catch(() => undefined);
  selected.value = { ...lesson, video_stream_url: null };
  if (isLearnerWorkspace.value) {
    const studentId = user.value!.id;
    void readLocalProgress(studentId, lesson.id).then(local => {
      if (selected.value?.id !== lesson.id || !local) return;
      selected.value = {
        ...selected.value,
        offline_watched_intervals: local.offlineWatchedIntervals || selected.value.offline_watched_intervals || [],
        ...(!selected.value.progress?.is_completed && local.pending && local.updatedAt > Date.parse(selected.value.progress?.last_watched_at || '')
          ? { progress: { ...(selected.value.progress || { watched_seconds: 0, progress_percentage: 0, is_completed: false, last_watched_at: null }), last_position_seconds: local.positionSeconds, last_watched_at: new Date(local.updatedAt).toISOString() } }
          : {}),
      };
      lastReportedSecond = selected.value.progress?.last_position_seconds ?? lastReportedSecond;
      const video = lessonVideo.value;
      if (video && video.readyState >= HTMLMediaElement.HAVE_METADATA && video.paused && !video.seeking && video.currentTime <= 0.5 && !selected.value.progress?.is_completed) {
        const resumeSeconds = Math.max(0, local.positionSeconds);
        if (resumeSeconds > 0.5) { pendingResumePosition = { lessonId: lesson.id, seconds: resumeSeconds }; video.currentTime = resumeSeconds; }
      }
    }).catch(() => { syncNotice.value = 'Your saved position is unavailable on this device. Your online progress is still available.'; });
  }
  selectedSubtitleLanguage.value = 'off';
  playbackInitializing.value = false;
  videoBuffering.value = false;
  videoMediaError.value = '';
  pendingVideoPlayLessonId = null;
  pendingResumePosition = null;
  realizationText.value = lesson.realization_text || ''; realizationQuestion.value = lesson.realization_questions || ''; realizationNotice.value = ''; realizationError.value = '';
  navigationNotice.value = '';
  autoplayOnLoad = autoplay;
  pendingVideoPlayLessonId = autoplay ? lesson.id : null;
  autoplayBlocked.value = false;
  replayRequired.value = false;
  playbackError.value = '';
  lastReportedSecond = lesson.progress?.last_position_seconds ?? -1;
  if (!lesson.has_video) return;
  playbackInitializing.value = true;
  try {
    const memberPreview = user.value?.role === 'member';
    const session = await api(memberPreview ? `/api/member/lessons/${lesson.id}/preview-session` : `/api/lessons/${lesson.id}/playback-session`, { method: 'POST' });
    if (selected.value?.id !== lesson.id) {
      if (!memberPreview) await api(`/api/lessons/${lesson.id}/playback-session/revoke`, { method: 'POST', body: JSON.stringify({ playback_token: session.playback_token }) }).catch(() => undefined);
      return;
    }
    playbackToken = memberPreview ? null : session.playback_token;
    playbackExpiresAt = Date.now() + session.expires_in_seconds * 1000;
    videoBuffering.value = true;
    selected.value = { ...selected.value!, video_stream_url: session.video_url, subtitle_tracks: [] };
    scheduleVideoLoadWarning(lesson.id);
    if (!memberPreview) schedulePlaybackRenewal(lesson.id);
    void loadSubtitleTracks(lesson.id);
  } catch (caught) {
    playbackError.value = 'We couldn’t open the video. Please try again.';
  } finally {
    playbackInitializing.value = false;
  }
}
async function loadSubtitleTracks(lessonId: number) {
  try {
    const response = await api(user.value?.role === 'member' ? `/api/member/lessons/${lessonId}/subtitles` : `/api/lessons/${lessonId}/subtitles`);
    if (selected.value?.id !== lessonId) return;
    const tracks = Array.isArray(response.tracks)
      ? response.tracks.filter((track: SubtitleTrack) => typeof track.language === 'string' && typeof track.url === 'string')
      : [];
    selected.value = { ...selected.value, subtitle_tracks: tracks };
    const defaultTrack = tracks.find((track: SubtitleTrack) => track.default);
    if (defaultTrack) { selectedSubtitleLanguage.value = defaultTrack.url; lastSelectedSubtitleLanguage.value = defaultTrack.url; }
    await nextTick();
    if (selected.value?.id !== lessonId || !lessonVideo.value) return;
    for (const element of Array.from(lessonVideo.value.querySelectorAll<HTMLTrackElement>('track[kind="subtitles"]'))) {
      const textTrack = element.track;
      if (element.readyState !== HTMLTrackElement.ERROR && textTrack.mode !== 'hidden' && textTrack.mode !== 'showing') textTrack.mode = 'hidden';
    }
    await applySubtitleLanguage();
  } catch {
    // Subtitle availability must not prevent a student from watching the video.
  }
}
async function changeSubtitleLanguage(event: Event) {
  const language = (event.target as HTMLSelectElement).value;
  selectedSubtitleLanguage.value = language;
  if (language !== 'off') lastSelectedSubtitleLanguage.value = language;
  await applySubtitleLanguage();
}
async function toggleSubtitleCaptions() {
  if (selectedSubtitleLanguage.value === 'off') {
    const available = selected.value?.subtitle_tracks?.map(track => track.url) ?? [];
    selectedSubtitleLanguage.value = available.includes(lastSelectedSubtitleLanguage.value)
      ? lastSelectedSubtitleLanguage.value
      : available[0] ?? 'off';
    lastSelectedSubtitleLanguage.value = selectedSubtitleLanguage.value;
  } else {
    lastSelectedSubtitleLanguage.value = selectedSubtitleLanguage.value;
    selectedSubtitleLanguage.value = 'off';
  }
  await applySubtitleLanguage();
}
async function applySubtitleLanguage() {
  await nextTick();
  const video = lessonVideo.value;
  if (!video) return;
  for (const track of Array.from(video.textTracks)) {
    const element = Array.from(video.querySelectorAll<HTMLTrackElement>('track[kind="subtitles"]')).find(item => item.track === track);
    track.mode = selectedSubtitleLanguage.value !== 'off' && element?.getAttribute('src') === selectedSubtitleLanguage.value
      ? 'showing'
      : 'hidden';
  }
  synchronizeSubtitleSelection();
}
function clearPlaybackRenewal() {
  if (playbackRenewalTimer) clearTimeout(playbackRenewalTimer);
  playbackRenewalTimer = null;
}
function schedulePlaybackRenewal(lessonId: number, retry = false) {
  clearPlaybackRenewal();
  const renewalLead = retry ? 30_000 : 5 * 60_000;
  const delay = Math.max(1000, playbackExpiresAt - Date.now() - renewalLead);
  playbackRenewalTimer = setTimeout(() => void renewPlaybackSession(lessonId), delay);
}
function clearVideoLoadWarning() {
  if (videoLoadTimer) clearTimeout(videoLoadTimer);
  videoLoadTimer = null;
}
function scheduleVideoLoadWarning(lessonId: number) {
  clearVideoLoadWarning();
  videoLoadTimer = setTimeout(() => {
    if (selected.value?.id !== lessonId || !videoBuffering.value) return;
    videoBuffering.value = false;
    videoMediaError.value = 'The video is taking longer than expected to load. Please wait a moment or try again.';
  }, 20_000);
}
function retryLessonVideo() {
  const lesson = selected.value;
  if (!lesson) return;
  videoMediaError.value = '';
  videoBuffering.value = true;
  void watchLesson(lesson, false);
}
async function renewPlaybackSession(lessonId: number) {
  const token = playbackToken;
  if (!token || selected.value?.id !== lessonId) return;
  try {
    const result = await api(`/api/lessons/${lessonId}/playback-session/renew`, { method: 'POST', body: JSON.stringify({ playback_token: token }) });
    if (selected.value?.id !== lessonId || playbackToken !== token) return;
    playbackExpiresAt = Date.now() + result.expires_in_seconds * 1000;
    playbackError.value = '';
    schedulePlaybackRenewal(lessonId);
  } catch (caught) {
    if (Date.now() < playbackExpiresAt - 1000 && selected.value?.id === lessonId) {
      playbackError.value = 'The video is still playing. We are trying to keep it connected.';
      schedulePlaybackRenewal(lessonId, true);
    } else {
      playbackError.value = 'Video access ended. Please close the lesson and open it again.';
    }
  }
}
function renewPlaybackWhenReturning() {
  if (selected.value && playbackToken && playbackExpiresAt - Date.now() < 6 * 60_000) void renewPlaybackSession(selected.value.id);
}
async function submitRealization() {
  if (!isLearnerWorkspace.value) return;
  if (!selected.value || realizationSaving.value) return;
  realizationSaving.value = true; realizationNotice.value = ''; realizationError.value = '';
  try {
    const lessonId = selected.value.id;
    const wasSubmitted = selected.value.realization_submitted;
    await api(`${user.value?.role === 'member' ? '/api/member' : '/api'}/lessons/${lessonId}/realizations`, { method: wasSubmitted ? 'PUT' : 'POST', body: JSON.stringify({ realization: realizationText.value, questions: realizationQuestion.value }) });
    realizationNotice.value = wasSubmitted ? 'Your changes have been saved.' : 'Your reflection has been saved.';
    await refreshStudentLearning(lessonId);
    navigationNotice.value = nextLesson.value ? 'Your reflection is saved. The next lesson is ready when you are.' : 'Your reflection is saved.';
  } catch { realizationError.value = 'We couldn’t save your reflection. Please try again.'; }
  finally { realizationSaving.value = false; }
}
async function saveRealizationQuestions() {
  if (!isLearnerWorkspace.value) return;
  if (!selected.value || !realizationQuestion.value.trim() || realizationSaving.value) return;
  realizationSaving.value = true; realizationError.value = ''; realizationNotice.value = '';
  try { await api(`/api/lessons/${selected.value.id}/realization-questions`, { method: 'PUT', body: JSON.stringify({ questions: realizationQuestion.value }) }); realizationNotice.value = 'Your questions have been saved.'; await refreshStudentLearning(selected.value.id); }
  catch { realizationError.value = 'We couldn’t save your question. Please try again.'; }
  finally { realizationSaving.value = false; }
}
async function submitMilestoneResponse() {
  if (!milestone.value || milestoneSaving.value) return;
  milestoneSaving.value = true; milestoneError.value = '';
  try {
    await api('/api/lesson-milestone-response', { method: 'POST', body: JSON.stringify({ response: milestoneDraft.value }) });
    milestone.value = { ...milestone.value, response_submitted: true, response: milestoneDraft.value };
    milestoneOpen.value = false;
  } catch (caught) { milestoneError.value = (caught as Error).message; }
  finally { milestoneSaving.value = false; }
}
async function refreshStudentLearning(lessonId = selected.value?.id) {
  const response = await api(user.value?.role === 'member' ? '/api/member/learning' : '/api/learning');
  categories.value = response.categories;
  milestone.value = response.milestone;
  if (milestone.value && !milestone.value.response_submitted) milestoneOpen.value = true;
  if (lessonId !== undefined) {
    const refreshed = response.categories.flatMap((category: Category) => category.lessons).find((lesson: Lesson) => lesson.id === lessonId);
    if (refreshed && selected.value?.id === lessonId) selected.value = {
      ...refreshed,
      video_stream_url: selected.value.video_stream_url,
      subtitle_tracks: selected.value.subtitle_tracks,
      offline_watched_intervals: selected.value.offline_watched_intervals,
    };
  }
}
function lessonPage(category: Category) { return Math.min(lessonPages.value[category.id] ?? 0, lessonPageCount(category) - 1); }
function setLessonPage(category: Category, page: number) { lessonPages.value[category.id] = Math.max(0, Math.min(page, lessonPageCount(category) - 1)); }
function formatTime(seconds?: number) { if (seconds === undefined || seconds === null) return 'On demand'; if (seconds < 60) return `${seconds} sec`; const minutes = Math.floor(seconds / 60); const remainder = seconds % 60; return remainder ? `${minutes} min ${remainder} sec` : `${minutes} min`; }
function updateLessonProgress(lessonId: number, progress: LessonProgress) {
  categories.value = categories.value.map(category => ({
    ...category,
    lessons: category.lessons.map(lesson => lesson.id === lessonId ? { ...lesson, progress } : lesson),
  }));
  if (selected.value?.id === lessonId) selected.value = { ...selected.value, progress };
}
function updateOfflineLessonIntervals(lessonId: number, intervals: Array<[number, number]>) {
  categories.value = categories.value.map(category => ({
    ...category,
    lessons: category.lessons.map(lesson => lesson.id === lessonId ? { ...lesson, offline_watched_intervals: intervals } : lesson),
  }));
  if (selected.value?.id === lessonId) selected.value = { ...selected.value, offline_watched_intervals: intervals };
}
function offlineCoveragePercentage(lesson: Lesson): number {
  const duration = Math.max(0, lesson.duration_seconds || 0);
  if (!duration) return 0;
  const credited = lesson.progress?.verified_watched_intervals || [];
  let remaining = 0;
  for (const [start, end] of lesson.offline_watched_intervals || []) {
    let pieces: Array<[number, number]> = [[start, end]];
    for (const [verifiedStart, verifiedEnd] of credited) {
      pieces = pieces.flatMap(([pieceStart, pieceEnd]) => {
        if (verifiedEnd <= pieceStart || verifiedStart >= pieceEnd) return [[pieceStart, pieceEnd]];
        const next: Array<[number, number]> = [];
        if (verifiedStart > pieceStart) next.push([pieceStart, verifiedStart]);
        if (verifiedEnd < pieceEnd) next.push([verifiedEnd, pieceEnd]);
        return next;
      });
    }
    remaining += pieces.reduce((sum, [pieceStart, pieceEnd]) => sum + Math.max(0, pieceEnd - pieceStart), 0);
  }
  return Math.min(100, Math.ceil(remaining / duration * 100));
}
function scheduleSyncRetry(studentId: number) {
  if (syncRetryTimer) return;
  const delay = Math.min(300000, 5000 * (2 ** Math.min(syncRetryCount++, 6)));
  syncRetryTimer = window.setTimeout(() => { syncRetryTimer = null; void syncPendingProgress(studentId); }, delay);
}
function postPlaybackUpdate(update: PlaybackUpdate, local?: OfflineLessonProgress): Promise<LessonProgress | null> {
  if (!isLearnerWorkspace.value) return Promise.resolve(null);
  const task = playbackQueue.catch(() => null).then(async () => {
    try {
      const response = await api(`${user.value?.role === 'member' ? '/api/member' : '/api'}/lessons/${update.lessonId}/progress`, {
        method: 'PUT',
        body: JSON.stringify({
          position_seconds: update.positionSeconds, is_playing: update.isPlaying,
          ...(local ? { sync: {
            update_id: local.updateId, playback_session_id: local.playbackSessionId, sequence: local.sequence,
            base_revision: local.baseRevision, watched_intervals: local.watchedIntervals,
          } } : {}),
        }),
      });
      const progress = response.progress as LessonProgress;
      if (response.sync) lastSyncOutcome.value = { updateId: response.sync.update_id, status: response.sync.status, positionAccepted: response.sync.position_accepted };
      if (selected.value?.id === update.lessonId && (progress.sync_revision || 0) >= (selected.value.progress?.sync_revision || 0)) {
        let confirmed = progress;
        try {
          const currentLocal = await readLocalProgress(user.value!.id, update.lessonId);
          if (local && currentLocal?.pending && currentLocal.sequence > local.sequence) {
            confirmed = { ...progress, last_position_seconds: currentLocal.positionSeconds, last_watched_at: new Date(currentLocal.updatedAt).toISOString() };
          }
        } catch { /* A server response remains usable if local storage is unavailable. */ }
        updateLessonProgress(update.lessonId, confirmed);
      }
      playbackError.value = '';
      if (response.sync?.status === 'conflict' || response.sync?.status === 'stale') syncNotice.value = 'Your saved progress is safe. A newer saved position is being kept.';
      return progress;
    } catch (e) {
      playbackError.value = '';
      syncNotice.value = 'Your progress is saved on this device and is waiting to update.';
      const status = (e as Error & { status?: number }).status;
      connectionState.value = status === 401 || status === 403 ? 'auth' : navigator.onLine ? 'backend' : 'offline';
      if (status !== 401 && status !== 403 && user.value?.id) scheduleSyncRetry(user.value!.id);
      return null;
    }
  });
  playbackQueue = task;
  return task;
}
async function syncPlayback(event: Event, lessonId: number, isPlaying: boolean, force = false): Promise<LessonProgress | null> {
  if (!isLearnerWorkspace.value) return null;
  const video = event.currentTarget as HTMLVideoElement;
  const second = Math.max(0, Math.floor(video.currentTime));
  const studentId = user.value!.id;
  const captureAt = Date.now();
  const previousCapture = lastCapture;
  let interval: Array<[number, number]> = [];
  if (isPlaying && previousCapture?.lessonId === lessonId && captureAt - previousCapture.at <= 10000) {
    const elapsed = (captureAt - previousCapture.at) / 1000;
    const advance = second - previousCapture.position;
    if (advance > 0 && advance <= elapsed * 2 + 2) interval = [[previousCapture.position, second]];
  }
  lastCapture = { lessonId, position: second, at: captureAt };
  try {
    const local = await saveLocalProgress({ studentId, lessonId, durationSeconds: Math.floor(video.duration || selected.value?.duration_seconds || 0), positionSeconds: second, watchedIntervals: interval, baseRevision: selected.value?.progress?.sync_revision || 0, offlinePlayback: !navigator.onLine });
    if (local.offlineWatchedIntervals?.length) updateOfflineLessonIntervals(lessonId, local.offlineWatchedIntervals);
    syncNotice.value = navigator.onLine ? 'Your progress is saved.' : 'Your progress is saved on this device.';
    const base = selected.value?.progress || { watched_seconds: 0, progress_percentage: 0, is_completed: false, last_watched_at: null, sync_revision: 0 };
    updateLessonProgress(lessonId, { ...base, last_position_seconds: second, last_watched_at: new Date(local.updatedAt).toISOString() });
    if (!force && Math.abs(second - lastReportedSecond) < 4) return null;
    lastReportedSecond = second;
    return await postPlaybackUpdate({ lessonId, positionSeconds: second, isPlaying }, local);
  } catch { syncNotice.value = 'Your progress could not be saved on this device.'; }
  return null;
}
async function syncPendingProgress(studentId: number) {
  if (syncInProgress || !navigator.onLine) return;
  syncInProgress = true;
  try {
    const probe = await fetch('/api/me', { credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: AbortSignal.timeout(5000) });
    if (probe.status === 401 || probe.status === 403) { connectionState.value = 'auth'; syncNotice.value = 'Please sign in again to update your saved progress.'; return; }
    if (!probe.ok) { connectionState.value = 'backend'; scheduleSyncRetry(studentId); return; }
    connectionState.value = 'good';
    const pending = await pendingLocalProgress(studentId);
    for (const record of pending) {
      const result = await postPlaybackUpdate({ lessonId: record.lessonId, positionSeconds: record.positionSeconds, isPlaying: false }, record);
      if (!result) break;
      const outcome = lastSyncOutcome.value;
      if (outcome?.updateId === record.updateId && (outcome.status === 'conflict' || outcome.status === 'stale')) {
        await markLocalConflict(record);
        syncNotice.value = 'Your saved progress is safe. A newer saved position is being kept.';
      } else {
        await acknowledgeLocalProgress(record);
        syncNotice.value = record.offlineWatchedIntervals?.length
          ? 'Your saved position is up to date. Please watch the parts you viewed offline again while online so they count toward completing this lesson.'
          : 'Your progress is up to date.';
      }
    }
    syncRetryCount = 0;
  } catch {
    connectionFailures++;
    connectionState.value = navigator.onLine ? 'backend' : 'offline';
    syncNotice.value = 'Your progress is saved on this device and is waiting to update.';
    if (!syncRetryTimer) {
      scheduleSyncRetry(studentId);
    }
  } finally { syncInProgress = false; }
}
async function checkConnection() {
  if (!navigator.onLine) { connectionState.value = 'offline'; return; }
  const started = Date.now();
  try {
    const response = await fetch('/api/me', { credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: AbortSignal.timeout(5000) });
    if (response.status === 401 || response.status === 403) { connectionState.value = 'auth'; return; }
    if (!response.ok) { connectionState.value = 'backend'; return; }
    connectionFailures = 0;
    if (Date.now() - started > 1500) slowResponses++; else slowResponses = Math.max(0, slowResponses - 1);
    connectionState.value = slowResponses >= 2 ? 'slow' : 'good';
    if (isLearnerWorkspace.value) void syncPendingProgress(user.value!.id);
  } catch { connectionFailures++; connectionState.value = connectionFailures >= 2 ? 'backend' : 'checking'; }
}
async function resumePlayback(event: Event, lessonId: number) {
  const video = event.currentTarget as HTMLVideoElement;
  const lesson = selected.value?.id === lessonId ? selected.value : null;
  if (!lesson) return;
  const resumeSeconds = lesson.progress?.is_completed ? 0 : Math.max(0, Number(lesson.progress?.last_position_seconds || 0));
  if (Math.abs(video.currentTime - resumeSeconds) > 0.5) {
    pendingResumePosition = { lessonId, seconds: resumeSeconds };
    video.currentTime = resumeSeconds;
  } else pendingResumePosition = null;
  if (autoplayOnLoad) pendingVideoPlayLessonId = lessonId;
  autoplayOnLoad = false;
  void syncPlayback(event, lessonId, false, true);
  startVideoWhenReady(video, lessonId);
}
function startVideoWhenReady(video: HTMLVideoElement, lessonId: number) {
  const resume = pendingResumePosition?.lessonId === lessonId ? pendingResumePosition : null;
  if (selected.value?.id !== lessonId || lessonVideo.value !== video || video.seeking || resume
    || video.readyState < HTMLMediaElement.HAVE_FUTURE_DATA) return;
  clearVideoLoadWarning();
  videoBuffering.value = false;
  if (pendingVideoPlayLessonId === lessonId) {
    pendingVideoPlayLessonId = null;
    void tryPlay(video);
  }
}
function handleVideoCanPlay(event: Event, lessonId: number) {
  const video = event.currentTarget as HTMLVideoElement;
  if (video.readyState >= HTMLMediaElement.HAVE_CURRENT_DATA) videoMediaError.value = '';
  startVideoWhenReady(video, lessonId);
}
function pauseForBuffering(video: HTMLVideoElement, lessonId: number) {
  if (selected.value?.id !== lessonId) return;
  if (video.readyState < HTMLMediaElement.HAVE_CURRENT_DATA) videoBuffering.value = true;
  scheduleVideoLoadWarning(lessonId);
}
function handleVideoWaiting(event: Event, lessonId: number) {
  pauseForBuffering(event.currentTarget as HTMLVideoElement, lessonId);
}
function handleVideoStalled(event: Event, lessonId: number) {
  const video = event.currentTarget as HTMLVideoElement;
  if (video.readyState < HTMLMediaElement.HAVE_FUTURE_DATA) pauseForBuffering(video, lessonId);
}
function handleVideoSeeking(event: Event, lessonId: number) {
  pauseForBuffering(event.currentTarget as HTMLVideoElement, lessonId);
}
function handleVideoSeeked(event: Event, lessonId: number) {
  const video = event.currentTarget as HTMLVideoElement;
  if (pendingResumePosition?.lessonId === lessonId && Math.abs(video.currentTime - pendingResumePosition.seconds) <= 0.5) pendingResumePosition = null;
  startVideoWhenReady(video, lessonId);
}
function handleVideoPlaying(event: Event, lessonId: number) {
  if (selected.value?.id === lessonId) {
    clearVideoLoadWarning();
    videoBuffering.value = false;
    videoMediaError.value = '';
  }
}
function handleVideoError(event: Event, lessonId: number) {
  if (selected.value?.id !== lessonId) return;
  clearVideoLoadWarning();
  videoBuffering.value = false;
  videoMediaError.value = 'We couldn’t load the video. Please check your internet connection and try again.';
}
async function tryPlay(video: HTMLVideoElement) {
  try {
    await video.play();
    autoplayBlocked.value = false;
  } catch {
    autoplayBlocked.value = true;
  }
}
async function continueAfterAutoplayBlock() {
  const video = document.querySelector<HTMLVideoElement>('.lesson-modal video');
  if (!video) return;
  autoplayBlocked.value = false;
  await tryPlay(video);
}
async function replayLesson() {
  const video = document.querySelector<HTMLVideoElement>('.lesson-modal video');
  if (!video) return;
  video.currentTime = 0;
  replayRequired.value = false;
  playbackError.value = '';
  await tryPlay(video);
}
function handlePlay(event: Event, lessonId: number) {
  const video = event.currentTarget as HTMLVideoElement;
  if (selected.value?.id !== lessonId) return;
  if (video.readyState < HTMLMediaElement.HAVE_FUTURE_DATA || video.seeking) {
    pendingVideoPlayLessonId = lessonId;
    videoBuffering.value = true;
    scheduleVideoLoadWarning(lessonId);
    video.pause();
    return;
  }
  void syncPlayback(event, lessonId, true, true);
}
function handlePause(event: Event, lessonId: number) {
  const video = event.currentTarget as HTMLVideoElement;
  if (closingVideos.has(video)) return;
  void syncPlayback(event, lessonId, false, true);
}
function handleTimeUpdate(event: Event, lessonId: number) {
  const video = event.currentTarget as HTMLVideoElement;
  if (Math.abs(Math.floor(video.currentTime) - lastReportedSecond) >= 4) {
    void syncPlayback(event, lessonId, !video.paused && !video.ended);
  }
}
async function handleEnded(event: Event, lessonId: number) {
  if (user.value?.role === 'member' && memberSection.value !== 'learning') { navigationNotice.value = 'Preview complete. No student progress was changed.'; return; }
  const progress = await syncPlayback(event, lessonId, false, true);
  if (!progress?.is_completed) {
    const lesson = selected.value;
    const threshold = lesson?.required_watch_percentage ?? 50;
    const watched = Math.floor(progress?.progress_percentage ?? lesson?.progress?.progress_percentage ?? 0);
    const remaining = Math.max(0, threshold - watched);
    playbackError.value = watched < threshold
      ? `You have watched ${watched}% of this lesson. At least ${threshold}% is required to complete it. Please continue watching unwatched portions. Your existing progress has been saved.`
      : 'You have watched enough. Save your reflection to complete this lesson. Your progress has been saved.';
    navigationNotice.value = watched < threshold
      ? `${remaining}% more needs to be watched. Continue with parts you have not watched yet.`
      : 'Please save your reflection to complete this lesson.';
    replayRequired.value = watched < threshold;
    return;
  }
  playbackError.value = '';
  replayRequired.value = false;
  await refreshStudentLearning(lessonId);
  navigationNotice.value = selected.value?.realization_submitted
    ? 'Lesson complete. Use Next Lesson when you are ready.'
    : 'Lesson complete. Save your reflection above to unlock the next lesson.';
}
async function continueWatching() {
  const video = lessonVideo.value;
  const lesson = selected.value;
  if (!video || !lesson) return;
  playbackError.value = '';
  navigationNotice.value = '';
  replayRequired.value = false;
  if (video.ended || video.currentTime >= video.duration - 0.5) {
    const intervals = lesson.progress?.verified_watched_intervals ?? [];
    let position = 0;
    for (const [start, end] of intervals) {
      if (start > position) break;
      position = Math.max(position, end);
    }
    if (position >= video.duration) position = 0;
    video.currentTime = position;
  }
  await tryPlay(video);
}
async function closeLesson() {
  if (closingLessonModal) return;
  closingLessonModal = true;
  const video = document.querySelector<HTMLVideoElement>('.lesson-modal video');
  const lessonId = selected.value?.id;
  const positionSeconds = video ? Math.floor(video.currentTime) : 0;
  const durationSeconds = Math.floor(video?.duration || selected.value?.duration_seconds || 0);
  if (video) {
    closingVideos.add(video);
    video.pause();
  }
  try {
    clearVideoLoadWarning();
    if (video && lessonId && isLearnerWorkspace.value) {
      let local: OfflineLessonProgress | undefined;
      try { local = await saveLocalProgress({ studentId: user.value!.id, lessonId, durationSeconds, positionSeconds, watchedIntervals: [], baseRevision: selected.value?.progress?.sync_revision || 0 }); }
      catch { syncNotice.value = 'Your latest position could not be saved on this device.'; }
      if (local) void postPlaybackUpdate({ lessonId, positionSeconds, isPlaying: false }, local);
    }
    const token = playbackToken;
    clearPlaybackRenewal();
    playbackToken = null;
    playbackExpiresAt = 0;
    selectedSubtitleLanguage.value = 'off';
    pendingVideoPlayLessonId = null;
    pendingResumePosition = null;
    videoBuffering.value = false;
    selected.value = null;
    if (lessonId && token && isLearnerWorkspace.value) void api(`/api/lessons/${lessonId}/playback-session/revoke`, { method: 'POST', body: JSON.stringify({ playback_token: token }) }).catch(() => undefined);
  } finally { closingLessonModal = false; }
}
onMounted(() => {
  void loadBranding();
  window.addEventListener('branding-updated', (event) => void loadBranding((event as CustomEvent<Branding>).detail));
  document.addEventListener('visibilitychange', renewPlaybackWhenReturning);
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'hidden') {
      const video = lessonVideo.value, lessonId = selected.value?.id;
      if (video && lessonId && isLearnerWorkspace.value) void syncPlayback({ currentTarget: video } as unknown as Event, lessonId, false, true);
    }
  });
  window.addEventListener('online', checkConnection);
  window.addEventListener('offline', () => { connectionState.value = 'offline'; });
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') void checkConnection(); });
  void checkConnection();
  window.setInterval(() => void checkConnection(), 60000);
  load();
  window.addEventListener('pagehide', () => {
    const video = lessonVideo.value;
    const lessonId = selected.value?.id;
    if (!video || !lessonId || !isLearnerWorkspace.value) return;
    // Keep pagehide on the same IndexedDB-first, revision-aware path; periodic snapshots are the durability fallback.
    void syncPlayback({ currentTarget: video } as unknown as Event, lessonId, false, true);
  });
});

</script>

<template>
  <PublicLanding v-if="!loading && !user && isPublicLanding" />
  <main v-else-if="loading" class="loading"><div class="spinner"></div><span>Getting your learning space ready…</span></main>
  <section v-else-if="!user" class="auth-page">
    <div class="auth-art">
      <div class="art-mark">
        <!-- <GraduationCap :size="28" /> -->
         <img src="https://biblestudy.zcmc.org.ph/storage/branding/zcmc-logo.svg" alt="Logo" class="w-7 h-7 object-contain" />
      </div>
      <div><p class="eyebrow">A LITTLE PROGRESS, EVERY DAY</p><h1>Make room<br>to grow.</h1><p class="art-copy">A calmer way to learn, one lesson at a time.</p></div>
      <div class="art-footer">{{ branding.brand_name }} <span>·</span> {{ branding.brand_description }}</div>
    </div>
    <div class="auth-form-wrap">
      <form v-if="resetToken" class="auth-form" @submit.prevent="submitReset"><div class="mobile-brand"><!--<GraduationCap />--><img src="https://biblestudy.zcmc.org.ph/storage/branding/zcmc-logo.svg" alt="Logo" class="w-7 h-7 object-contain" /><span><b>{{ branding.brand_name }}</b><small>{{ branding.brand_description }}</small></span></div><p class="eyebrow">ACCOUNT RECOVERY</p><h2>Choose a new password.</h2><p class="muted">Set a new password to get back to learning.</p><label>Email address<input v-model="resetEmail" name="email" type="email" autocomplete="email" required></label><label>New password<input name="password" type="password" autocomplete="new-password" required minlength="8" placeholder="At least 8 characters"></label><label>Confirm password<input name="password_confirmation" type="password" autocomplete="new-password" required minlength="8" placeholder="Enter it again"></label><p v-if="error" class="error">{{ error }}</p><button class="primary wide">Update password <ChevronRight :size="17" /></button></form>
      <form v-else-if="resetMode" class="auth-form" @submit.prevent="requestReset"><div class="mobile-brand"><!--<GraduationCap />--><img src="https://biblestudy.zcmc.org.ph/storage/branding/zcmc-logo.svg" alt="Logo" class="w-7 h-7 object-contain" /><span><b>{{ branding.brand_name }}</b><small>{{ branding.brand_description }}</small></span></div><p class="eyebrow">ACCOUNT RECOVERY</p><h2>Forgot your password?</h2><p class="muted">We’ll email you a link to choose a new one.</p><label>{{ loginMode ? 'Email or serial number' : 'Email address' }}<input name="email" :type="loginMode ? 'text' : 'email'" :autocomplete="loginMode ? 'username' : 'email'" required :placeholder="loginMode ? 'you@example.com or ADM-…' : 'you@example.com'"></label><p v-if="error" class="error">{{ error }}</p><p v-if="notice" class="success">{{ notice }}</p><button class="primary wide">Send reset link <ChevronRight :size="17" /></button><p class="switch"><button type="button" @click="resetMode = false; error = ''; notice = ''">Back to sign in</button></p></form>
      <form v-else class="auth-form" @submit.prevent="authenticate"><div class="mobile-brand"><!--<GraduationCap />--><img src="https://biblestudy.zcmc.org.ph/storage/branding/zcmc-logo.svg" alt="Logo" class="w-7 h-7 object-contain" /><span><b>{{ branding.brand_name }}</b><small>{{ branding.brand_description }}</small></span></div><p class="eyebrow">{{ loginMode ? 'WELCOME BACK' : 'GET STARTED' }}</p><h2>{{ loginMode ? 'Good to see you.' : 'Create your account.' }}</h2><p class="muted">{{ loginMode ? 'Pick up where you left off.' : 'Your next chapter starts here.' }}</p><p v-if="notice" class="success">{{ notice }}</p><label v-if="!loginMode">Your name<input name="name" autocomplete="name" required placeholder="Your Name"></label><label v-if="!loginMode">Country<input name="country" list="registration-countries" required placeholder="Search or type country"><datalist id="registration-countries"><option>Philippines</option><option>Singapore</option><option>United States</option><option>United Kingdom</option><option>Canada</option><option>Australia</option><option>Malaysia</option><option>Japan</option><option>South Korea</option><option>India</option></datalist></label><label v-if="!loginMode">Complete address<input name="address" autocomplete="street-address" required></label><label v-if="!loginMode">Phone number<div class="phone-input"><select name="phone_country_code" required aria-label="Country calling code"><option value="">Code</option><option value="+63">Philippines +63</option><option value="+65">Singapore +65</option><option value="+1">United States/Canada +1</option><option value="+44">United Kingdom +44</option><option value="+61">Australia +61</option><option value="+60">Malaysia +60</option><option value="+91">India +91</option><option value="+81">Japan +81</option><option value="+82">South Korea +82</option></select><input name="phone_number" inputmode="tel" autocomplete="tel-national" required placeholder="Phone number"></div></label><label v-if="!loginMode">Who invited you?<input name="who_invited" maxlength="191" required placeholder="Name, N/A, or where you heard about us"><small>If no one invited you, enter N/A. You may also indicate where you heard about us.</small></label><label>{{ loginMode ? 'Email or serial number' : 'Email address' }}<input name="email" :type="loginMode ? 'text' : 'email'" :autocomplete="loginMode ? 'username' : 'email'" required :placeholder="loginMode ? 'you@example.com or ADM-…' : 'you@example.com'"></label><label>Password<input name="password" type="password" :autocomplete="loginMode ? 'current-password' : 'new-password'" required minlength="8" placeholder="At least 8 characters"></label><label v-if="!loginMode">Confirm password<input name="password_confirmation" type="password" autocomplete="new-password" required minlength="8" placeholder="Enter it again"></label><p v-if="error" class="error" role="alert">{{ error }}</p><p v-if="authenticating" class="auth-progress" role="status">{{ loginMode ? 'Signing in…' : 'Creating your account…' }} Please keep this page open.</p><p v-if="registrationRecovery" class="muted">Use the sign-in or password-recovery option below to safely continue.</p><button class="primary wide" type="submit" :disabled="authenticating">{{ authenticating ? (loginMode ? 'Signing in…' : 'Creating account…') : (loginMode ? 'Sign in' : 'Create account') }} <ChevronRight :size="17" /></button><p v-if="loginMode" class="switch"><button type="button" :disabled="authenticating" @click="resetMode = true; error = ''">Forgot password?</button></p><p class="switch">{{ loginMode ? 'New to ' + branding.brand_name + '?' : 'Already have an account?' }} <button type="button" :disabled="authenticating" @click="loginMode = !loginMode; error = ''; registrationRecovery = false">{{ loginMode ? 'Create an account' : 'Sign in' }}</button></p></form>
    </div>
  </section>
  <section v-else-if="firstPasswordRequired" class="auth-page"><div class="auth-art"><div><p class="eyebrow">ACCOUNT SECURITY</p><h1>One quick<br>first step.</h1><p class="art-copy">Choose a personal password to continue to your portal.</p></div></div><div class="auth-form-wrap"><form class="auth-form" @submit.prevent="updateFirstPassword"><p class="eyebrow">PASSWORD UPDATE REQUIRED</p><h2>Set your password</h2><p class="muted">Your temporary password has been verified. Create a new password before continuing.</p><label>Current temporary password<input name="current_password" type="password" autocomplete="current-password" required></label><label>New password<input name="password" type="password" autocomplete="new-password" required minlength="8"></label><label>Confirm new password<input name="password_confirmation" type="password" autocomplete="new-password" required minlength="8"></label><p v-if="error" class="error" role="alert">{{ error }}</p><button class="primary wide">Update password <ChevronRight :size="17" /></button><button type="button" class="switch" @click="signOut">Sign out</button></form></div></section>
  <div v-else class="app-shell">
      <aside v-if="['admin','super_admin'].includes(user.role)" class="sidebar admin-sidebar" :class="{ 'sidebar-open': navOpen }">
        <a class="brand" href="/admin/dashboard">
          <img v-if="branding.logo_url" class="brand-logo" :src="branding.logo_url" alt="">
          <span v-else class="brand-icon"><!--<GraduationCap :size="21" />-->
            <img src="https://biblestudy.zcmc.org.ph/storage/branding/zcmc-logo.svg" alt="Logo" class="w-7 h-7 object-contain" />
          </span><span class="brand-copy"><b>{{ branding.brand_name }}</b><small>{{ branding.brand_description }}</small></span>
        </a>
        <div class="nav-label">ADMINISTRATION</div>
        <nav aria-label="Admin navigation">
          <a v-for="item in adminNavigation" :key="item.section" :href="'/admin/' + item.section" class="nav-item admin-nav-item" :class="{ active: adminSection === item.section }" :aria-current="adminSection === item.section ? 'page' : undefined" @click="navOpen = false">
            <component :is="item.icon" :size="18" />
            <span>{{ item.label }}</span>
          </a>
        </nav>
        <a href="/promotion" class="nav-item"><ChartNoAxesColumnIncreasing :size="18"/><span>Promotion campaigns</span></a>
        <div class="sidebar-bottom">
          <button class="profile" @click="signOut">
            <span class="avatar">{{ user.name.charAt(0).toUpperCase() }}</span>
            <span class="profile-text"><b>{{ user.name }}</b><small>Administrator</small></span>
            <LogOut :size="16" />
          </button>
        </div>
      </aside>
      <aside v-else-if="user.role === 'member' && memberSection !== 'learning'" class="sidebar" :class="{ 'sidebar-open': navOpen }">
        <a class="brand" href="/member/dashboard"><img v-if="branding.logo_url" class="brand-logo" :src="branding.logo_url" alt=""><span v-else class="brand-icon"><img src="https://biblestudy.zcmc.org.ph/storage/branding/zcmc-logo.svg" alt="Logo" class="w-7 h-7 object-contain" /></span><span class="brand-copy"><b>{{ branding.brand_name }}</b><small>Member workspace</small></span></a>
        <div class="nav-label">MEMBER SPACE</div><nav aria-label="Member navigation"><a v-for="item in [{id:'dashboard',label:'Dashboard',icon:LayoutDashboard},{id:'realizations',label:'Realizations',icon:ClipboardCheck},{id:'reports',label:'Reports',icon:FileText},{id:'student-view',label:'Student View',icon:BookOpen},...(user.is_learner?[{id:'learning',label:'My Learning',icon:GraduationCap}]:[])]" :key="item.id" :href="'/member/'+item.id" class="nav-item" :class="{active:memberSection===item.id}" @click.prevent="navigateMember(item.id as any)"><component :is="item.icon" :size="18"/><span>{{ item.label }}</span></a><a v-if="user.promotion_access" href="/promotion" class="nav-item"><ChartNoAxesColumnIncreasing :size="18"/><span>Promotion campaigns</span></a></nav>
        <div class="sidebar-bottom"><button class="profile" @click="signOut"><span class="avatar">{{ user.name.charAt(0).toUpperCase() }}</span><span class="profile-text"><b>{{ user.name }}</b><small>Member</small></span><LogOut :size="16"/></button></div>
      </aside>
      <aside v-else class="sidebar" :class="{ 'sidebar-open': navOpen }">
        <a class="brand" href="#">
          <img v-if="branding.logo_url" class="brand-logo" :src="branding.logo_url" alt="">
          <span v-else class="brand-icon"><!--<GraduationCap :size="21" />-->
            <img src="https://biblestudy.zcmc.org.ph/storage/branding/zcmc-logo.svg" alt="Logo" class="w-7 h-7 object-contain" />
          </span>
          <span class="brand-copy"><b>{{ branding.brand_name }}</b><small>{{ branding.brand_description }}</small></span>
        </a>
        <a v-if="user.role === 'member'" href="/member/dashboard" class="nav-item" @click.prevent="navigateMember('dashboard')">← Member workspace</a><div class="nav-label">YOUR SPACE</div>
        <nav>
          <a href="#" class="nav-item" :class="{ active: studentPage === 'home' }" @click.prevent="studentPage = 'home'; navOpen = false">
            <House :size="18" />Home
          </a>
          <!-- <a class="nav-item" href="#learning" @click="studentPage = 'home'">
            <BookOpen :size="18" />My learning
          </a>
          <a class="nav-item" href="#progress" @click="studentPage = 'home'">
            <Check :size="18" />Progress
          </a> -->
          <a v-if="user.role === 'student'" href="#zoom" class="nav-item" :class="{ active: studentPage === 'zoom' }" @click.prevent="studentPage = 'zoom'; navOpen = false">
            <Video :size="18" />My Zoom
          </a>
        <a v-if="user.role === 'student'" href="#referral" class="nav-item" :class="{ active: studentPage === 'referral' }" @click.prevent="studentPage = 'referral'; navOpen = false"><UsersRound :size="18" />Referral</a>
          <a v-if="user.role === 'student'" href="#profile" class="nav-item" :class="{ active: studentPage === 'profile' }" @click.prevent="studentPage = 'profile'; navOpen = false">
            <UserRound :size="18" />Profile
          </a>
          <a v-if="user.promotion_access" href="/promotion" class="nav-item"><ChartNoAxesColumnIncreasing :size="18" />Promotion campaigns</a>
        </nav>
        <div class="sidebar-bottom">
          <!--<div class="help-card">
            <div class="help-icon"><b>Keep your rhythm</b></div>
            <p>Small steps add up. You’re doing great.</p>
          </div>-->
          <button class="profile" @click="signOut">
            <span class="avatar">{{ user.name.charAt(0).toUpperCase() }}</span>
            <span class="profile-text"><b>{{ user.name }}</b><small>{{ user.role === 'member' ? 'Member' : 'Student' }}</small></span>
            <LogOut :size="16" />
          </button>
        </div>
      </aside>
    <div v-if="navOpen" class="backdrop" @click="navOpen = false"></div>
    <section class="main-area"><header class="topbar"><button class="icon-button mobile-menu" @click="navOpen = !navOpen"><Menu :size="20" /></button><span class="crumb"><span v-if="['admin','super_admin'].includes(user.role)">Administration</span><span v-else>Your space</span><ChevronRight :size="14" /> <b>{{ ['admin','super_admin'].includes(user.role) ? activeAdminPage.label : studentPage === 'profile' ? 'Profile' : studentPage === 'zoom' ? 'My Zoom' : studentPage === 'referral' ? 'Referral' : 'Home' }}</b></span><button class="profile-chip" @click="signOut"><span class="avatar small">{{ user.name.charAt(0).toUpperCase() }}</span><span>{{ user.name.split(' ')[0] }}</span><LogOut :size="15" /></button></header>
      <div v-if="['admin','super_admin'].includes(user.role)" class="content admin-content"><div class="welcome"><div><p class="eyebrow">ADMIN WORKSPACE</p><h1>{{ activeAdminPage.section === 'dashboard' ? 'Welcome, ' + user.name.split(' ')[0] + '.' : activeAdminPage.label }}</h1><p class="muted">{{ activeAdminPage.description }}</p></div></div><AdminDashboard v-if="activeAdminPage.section === 'dashboard'" :dashboard="adminDashboard" :loading="dashboardLoading" :error="dashboardError" @category-page-change="loadDashboard" /><AdminStudents v-else-if="activeAdminPage.section === 'students'" /><AdminBulkUsers v-else-if="activeAdminPage.section === 'users'" :can-import-admins="user.role === 'super_admin'" /><AdminAccounts v-else-if="activeAdminPage.section === 'accounts'" :can-manage-super-admins="user.role === 'super_admin'" /><AdminCategories v-else-if="activeAdminPage.section === 'categories'" /><AdminLessons v-else-if="activeAdminPage.section === 'lessons'" :user-id="user.id" /><AdminZoom v-else-if="activeAdminPage.section === 'zoom'" :can-manage-integration="user.role === 'super_admin'" /><AdminProgress v-else-if="activeAdminPage.section === 'progress'" /><AdminRealizations v-else-if="activeAdminPage.section === 'realizations'" /><AdminReports v-else-if="activeAdminPage.section === 'reports'" :user-id="user.id" /><AdminAccessLog v-else-if="activeAdminPage.section === 'access-log'" /><AdminSettings v-else /></div><div v-else-if="user.role === 'member' && memberSection !== 'learning'" class="content member-content"><div class="welcome"><div><p class="eyebrow">MEMBER WORKSPACE</p><h1>{{ memberSection === 'dashboard' ? 'Welcome, ' + user.name.split(' ')[0] + '.' : memberSection === 'student-view' ? 'Student View' : memberSection === 'reports' ? 'Lesson progress' : 'Realizations' }}</h1><p class="muted">{{ memberSection === 'student-view' ? 'Preview published lessons using the student experience.' : 'Your invited students and their learning activity.' }}</p></div></div><MemberDashboard v-if="memberSection === 'dashboard'" /><AdminRealizations v-else-if="memberSection === 'realizations'" :member-mode="true" /><AdminReports v-else-if="memberSection === 'reports'" :member-mode="true" :user-id="user.id" /><template v-else><div class="member-preview-note"><b>Student View</b><span>Published lesson previews do not record student progress or realizations.</span></div><div class="category-grid"><article v-for="category in categories" :key="category.id" class="category-card"><div class="card-top"><BookOpen :size="19"/><span class="lesson-count">{{ category.total_lessons }} lessons</span></div><h3>{{ category.name }}</h3><p class="category-desc">{{ category.description || 'Published lessons available to students.' }}</p><div class="lesson-cards"><button v-for="lesson in category.lessons" :key="lesson.id" class="lesson-tile" :disabled="!lesson.is_unlocked" @click="watchLesson(lesson,true)"><span class="lesson-tile-copy"><b>{{ lesson.title }}</b><small>{{ lesson.is_unlocked ? 'Preview lesson' : 'Locked by student access' }}</small></span></button></div></article></div></template></div><div v-else class="content"><div v-if="user.role === 'member' && memberSection === 'learning'" class="member-experience-indicator"><b>Student Experience Mode</b><span>Your learning activity is separate from student progress reports.</span></div><template v-if="studentPage === 'home'"><div class="welcome"><div><p class="eyebrow">{{ new Date().toLocaleDateString('en', { weekday: 'long', month: 'long', day: 'numeric' }).toUpperCase() }}</p><h1>Good day, {{ user.name.split(' ')[0] }}<span class="wave">&#33;</span></h1><p class="muted">Every lesson brings you a little further.</p></div><div class="streak"><span class="streak-icon">{{ completeLessons }}</span><div><b><small>of {{ totalLessons }} lessons</small></b><span>completed so far</span></div></div></div>
        <div v-if="enrollment.eligible && enrollment.status === 'needs_revision'" class="enrollment-notice enrollment-revision" role="alert"><FileText :size="21"/><div><b>Your enrollment form requires revisions</b><span>Please review and update the requested information, then resubmit your form.</span><blockquote v-if="enrollment.revision_reason"><strong>Admin instructions</strong><span>{{ enrollment.revision_reason }}</span></blockquote></div><button class="primary" @click="openEnrollmentForm">Edit Enrollment Form</button></div><div v-else-if="enrollment.eligible && enrollment.status !== 'approved'" class="enrollment-notice" role="status"><FileText :size="20"/><div><b>Official Enrollment Form is ready</b><span>{{ enrollment.status === 'not_started' ? 'Please complete and submit your enrollment information.' : 'Status: ' + enrollment.status.replace('_',' ') }}</span></div><button class="primary" @click="studentPage = 'profile'">{{ enrollment.status === 'not_started' ? 'Complete form' : 'Open form' }}</button></div><div v-if="enrollment.requirement_enabled && !enrollment.eligible && enrollment.status !== 'approved'" class="enrollment-notice enrollment-locked" role="status"><FileText :size="20"/><div><b>Enrollment form unlocks after your lesson</b><span>Complete Lesson {{ enrollment.lesson_number }} in {{ enrollment.category_name || 'the required category' }} to access the Official Enrollment Form.</span></div></div><div class="hero" :style="branding.hero_image_url ? { backgroundImage: `linear-gradient(90deg,rgb(6, 43, 69, .97) 0%, rgb(6, 43, 69,.90) 50%, rgb(6, 43, 69,.18) 100%), url('${branding.hero_image_url}')` } : undefined">
          <div class="hero-copy"><span class="hero-tag"><CirclePlay :size="14" /> YOUR NEXT STEP</span><h2>{{ continueLesson ? 'Ready when you are.' : 'A journey well learned.' }}</h2><p>{{ continueLesson ? `Pick up ${continueLesson.title} and keep your momentum going.` : 'You’ve completed every published lesson. Nice work.' }}</p><button v-if="continueLesson" class="hero-button" @click="watchLesson(continueLesson, true)"><Play :size="15" fill="currentColor" /> Continue learning <span v-if="continueLesson.progress?.last_position_seconds">· Resume at {{ formatTime(continueLesson.progress.last_position_seconds) }}</span></button></div>
            <div v-if="!branding.hero_image_url" class="hero-art">
              <div class="sun"></div>
              <div class="hill hill-back"></div>
              <div class="hill hill-front"></div>
              <div class="book-art"><BookOpen :size="49" :stroke-width="1.2" /></div>
            </div>
          <aside class="daily-verse"><span>DAILY VERSE</span><p>“{{ branding.daily_verse_text || 'Your word is a lamp to my feet and a light to my path.' }}”</p><b>{{ branding.daily_verse_reference || 'Psalm 119:105' }}</b></aside>
          </div>
        <div v-if="milestone" class="milestone-dashboard-banner"><div><p class="eyebrow">UPCOMING ZOOM DISCUSSION</p><h2>{{ milestone.lesson_title }}</h2><p>{{ milestone.message }}</p><p><b>{{ new Date(milestone.scheduled_at).toLocaleString() }}</b></p><p v-if="milestone.response_submitted" class="success">Your questions have been sent.</p></div><button class="secondary-button" type="button" @click="milestoneOpen=true">{{ milestone.response_submitted ? "View discussion" : "Share questions" }}</button><a v-if="milestone.join_url" class="primary" :href="milestone.join_url" target="_blank" rel="noopener noreferrer">Join your meeting</a></div><section id="learning" class="learning-section"><div class="section-heading"><div><p class="eyebrow">YOUR LEARNING ROADMAP</p><h2>Learning path</h2></div><div class="learning-tools"><div class="view-toggle" role="group" aria-label="Lesson view"><button :class="{ active: lessonView === 'grid' }" @click="lessonView = 'grid'">Grid</button><button :class="{ active: lessonView === 'list' }" @click="lessonView = 'list'">List</button></div><a href="#progress" class="text-link">View progress <ChevronRight :size="16" /></a></div></div><div v-if="learningLoadFailed" class="empty course-load-error" role="alert"><strong>Your courses could not be loaded.</strong><span>{{ error }}</span><button class="secondary-button" type="button" @click="user && load(user)">Try again</button></div><div v-else-if="learningLoaded && !categories.length" class="empty">No active course categories are available right now.</div><div class="category-grid"><article v-for="(category, i) in categories" :key="category.id" class="category-card" :style="{ backgroundColor: category.background_color || undefined }"><img v-if="category.thumbnail_url" class="category-thumb" :src="category.thumbnail_url" :alt="`${category.name} course artwork`"><div class="card-top"><span class="category-icon" :class="`tone-${i % 4}`"><BookOpen :size="19" /></span><span class="lesson-count">{{ category.completed_lessons }}/{{ category.total_lessons }} lessons</span></div><h3>{{ category.name }}</h3><p class="category-desc">{{ category.description || 'Build your knowledge at your own pace.' }}</p><div class="progress-meta"><span>{{ category.progress_percentage }}% complete</span><span>{{ category.total_lessons - category.completed_lessons }} to go</span></div><div class="progress-track"><span :style="{ width: `${category.progress_percentage}%` }"></span></div><div class="lesson-cards" :class="`lesson-cards-${lessonView}`"><button v-for="lesson in category.lessons.slice(lessonPage(category) * lessonsPerPage, lessonPage(category) * lessonsPerPage + lessonsPerPage)" :key="lesson.id" class="lesson-tile" :disabled="!lesson.is_unlocked" :aria-label="lesson.is_unlocked ? lesson.title : `${lesson.title} · Locked until the previous lesson is complete and its realization is submitted`" @click="watchLesson(lesson, true)"><span class="lesson-image-frame"><img v-if="lesson.thumbnail_url" :src="lesson.thumbnail_url" :alt="`${lesson.title} thumbnail`"><span v-else class="lesson-thumb-fallback"><BookOpen :size="24" /></span></span><span class="lesson-tile-copy"><b>{{ lesson.title }}</b><small>{{ !lesson.is_unlocked ? 'Locked' : lesson.progress?.is_completed ? 'Complete' : lesson.progress?.last_position_seconds ? 'Resume lesson' : 'Start lesson' }}</small></span></button></div><nav v-if="category.lessons.length > lessonsPerPage" class="lesson-pagination" :aria-label="`${category.name} lesson pages`"><button type="button" class="secondary-button" :disabled="lessonPage(category) === 0" @click="setLessonPage(category, lessonPage(category) - 1)">Previous</button><span>Page {{ lessonPage(category) + 1 }} of {{ lessonPageCount(category) }}</span><button type="button" class="secondary-button" :disabled="lessonPage(category) >= lessonPageCount(category) - 1" @click="setLessonPage(category, lessonPage(category) + 1)">Next</button></nav></article></div></section>
        <section id="progress" class="progress-overview"><div class="section-heading"><div><p class="eyebrow">YOUR MOMENTUM</p><h2>Progress overview</h2></div></div><div class="overview-card"><div class="overall-ring" :style="{ '--progress': `${overall * 3.6}deg` }"><div><b>{{ overall }}%</b><small>overall</small></div></div><div class="overview-text"><h3>You’re building a great habit.</h3><p>You’ve finished <b>{{ completeLessons }}</b> out of <b>{{ totalLessons }}</b> available lessons. Keep going at a pace that feels right.</p></div><div class="overview-stat"><span><Check :size="17" /></span><div><b>{{ completeLessons }}</b><small>lessons completed</small></div></div></div></section>
        </template>
        <ReferralWorkspace v-else-if="studentPage === 'referral' && user.role === 'student'" /><StudentZoom v-else-if="studentPage === 'zoom'" /><StudentProfile v-else :user="user" :enrollment-eligible="enrollment.eligible" @enrollment-submitted="enrollment.status = $event; enrollment.revision_reason = null" />
      </div>
    </section>
    <div v-if="milestoneOpen && milestone" class="modal-backdrop" @click.self="milestoneOpen=false"><section class="milestone-popup"><button class="modal-close" aria-label="Close discussion notification" @click="milestoneOpen=false"><X :size="19" /></button><p class="eyebrow">UPCOMING ZOOM DISCUSSION</p><h2>{{ milestone.lesson_title }}</h2><img v-if="milestone.image_url" :src="milestone.image_url" alt=""><p>{{ milestone.message }}</p><p>Scheduled {{ new Date(milestone.scheduled_at).toLocaleString() }}</p><a v-if="milestone.join_url" class="primary" :href="milestone.join_url" target="_blank" rel="noopener noreferrer">Join your individual meeting</a><p v-else class="muted">Your personal Zoom registration link is not available yet.</p><template v-if="!milestone.response_submitted"><form class="student-realization-form" @submit.prevent="submitMilestoneResponse"><label for="milestone-response">Questions and expectations for the discussion</label><textarea id="milestone-response" v-model="milestoneDraft" maxlength="10000" minlength="3" required rows="4"></textarea><p v-if="milestoneError" class="error" role="alert">{{milestoneError}}</p><button class="primary" :disabled="milestoneSaving">{{milestoneSaving?"Sending…":"Send questions"}}</button></form></template><p v-else class="success">Your response has been saved.</p></section></div>    <div v-if="selected" class="modal-backdrop" @click.self="closeLesson"><section class="lesson-modal"><button class="modal-close" aria-label="Close lesson" @click="closeLesson"><X :size="19" /></button><p class="eyebrow">LESSON</p><h2>{{ selected.title }}</h2><p class="muted">{{ selected.description || 'Take your time and enjoy this lesson.' }}</p><div class="lesson-modal-columns"><div class="lesson-video-panel"><div v-if="selected.video_stream_url" class="video-player-surface" @contextmenu.prevent><video ref="lessonVideo" class="video" controls controlsList="nodownload" disablePictureInPicture playsinline referrerpolicy="same-origin" :src="selected.video_stream_url" :data-lesson-id="selected.id" @contextmenu.prevent @loadedmetadata="resumePlayback($event, selected.id)" @loadeddata="handleVideoCanPlay($event, selected.id)" @canplay="handleVideoCanPlay($event, selected.id)" @playing="handleVideoPlaying($event, selected.id)" @waiting="handleVideoWaiting($event, selected.id)" @stalled="handleVideoStalled($event, selected.id)" @seeking="handleVideoSeeking($event, selected.id)" @seeked="handleVideoSeeked($event, selected.id)" @error="handleVideoError($event, selected.id)" @play="handlePlay($event, selected.id)" @pause="handlePause($event, selected.id)" @timeupdate="handleTimeUpdate($event, selected.id)" @ended="handleEnded($event, selected.id)"><track v-for="track in selected.subtitle_tracks || []" :key="track.url" kind="subtitles" :srclang="track.language" :label="track.label" :src="track.url" :default="track.default"></video><div v-if="videoBuffering" class="video-buffering-overlay" role="status">Loading video…</div><div v-if="videoMediaError" class="video-buffering-overlay video-buffering-error" role="alert"><span>{{ videoMediaError }}</span><button type="button" class="secondary-button" @click="retryLessonVideo">Try again</button></div></div><div v-else class="video-placeholder"><CirclePlay :size="38" /><span>{{ selected.has_video ? (playbackInitializing ? 'Preparing your lesson video…' : 'Lesson video access is unavailable.') : 'This lesson’s video hasn’t been added yet.' }}</span></div><div v-if="selected.video_stream_url && selected.subtitle_tracks?.length" class="closed-caption-control"><button type="button" class="cc-toggle" :aria-pressed="selectedSubtitleLanguage !== 'off'" @click="toggleSubtitleCaptions">CC <span>{{ selectedSubtitleLanguage === 'off' ? 'Off' : 'On' }}</span></button><label for="lesson-closed-captions">Language</label><select id="lesson-closed-captions" :value="selectedSubtitleLanguage" @change="changeSubtitleLanguage"><option value="off">Off</option><option v-for="track in selected.subtitle_tracks" :key="track.url" :value="track.url">{{ track.label }}</option></select></div></div><div class="lesson-activity-panel"><div class="lesson-status-area"><p v-if="isLearnerWorkspace" class="connection-status" :class="`connection-${connectionState}`" role="status">{{ connectionState === 'offline' ? 'You are offline. Your progress is saved on this device.' : connectionState === 'backend' ? 'Your progress is saved on this device and is waiting to update.' : connectionState === 'auth' ? 'Please sign in again to update your saved progress.' : connectionState === 'slow' ? 'Your progress is saved. It is taking longer than usual to update.' : connectionState === 'good' ? (syncNotice || 'Your progress is up to date.') : (syncNotice || 'Your progress is being saved.') }}</p><p v-if="isLearnerWorkspace && offlineCoveragePercentage(selected) > 0" class="offline-pending-status" role="status"><strong>Saved on this device · Awaiting verification</strong><span>Offline parts saved: {{ offlineCoveragePercentage(selected) }}%. Watch these parts again online before they count toward completing this lesson.</span><span>Counts toward completion: {{ Math.floor(selected.progress?.progress_percentage ?? 0) }}%</span></p><p v-if="playbackError" class="error playback-error" role="status">{{ playbackError }}</p><p v-if="navigationNotice" class="lesson-navigation-notice" role="status">{{ navigationNotice }}</p><button v-if="autoplayBlocked" class="primary continue-button" @click="continueAfterAutoplayBlock">Continue lesson <Play :size="16" fill="currentColor" /></button><button v-if="replayRequired" class="primary continue-button" @click="continueWatching">Continue Watching <Play :size="16" fill="currentColor" /></button></div><form v-if="isLearnerWorkspace" class="student-realization-form" @submit.prevent="submitRealization"><label for="student-realization">What is your take away from this lesson?</label><textarea id="student-realization" v-model="realizationText" maxlength="20000" required minlength="3" rows="3" placeholder="Write a short reflection or describe what you practiced."></textarea><label for="student-lesson-questions">Questions about this lesson <span class="optional-label">Optional</span></label><textarea id="student-lesson-questions" v-model="realizationQuestion" maxlength="10000" rows="3" placeholder="Ask a question for your teacher."></textarea><div class="realization-status-area"><p v-if="realizationNotice" class="success" role="status">{{ realizationNotice }}</p><p v-if="realizationError" class="error" role="alert">{{ realizationError }}</p></div><button class="primary" :disabled="realizationSaving">{{ realizationSaving ? 'Saving…' : 'Save realization' }}</button></form><p v-if="user.role === 'member' && memberSection !== 'learning'" class="member-preview-note">Preview mode · playback, progress, and reflection are not saved.</p><div class="modal-footer"><span><Clock3 :size="16" /> {{ formatTime(selected.duration_seconds) }}</span><span v-if="selected.progress?.is_completed" class="completed-pill"><Check :size="16" /> Lesson complete</span></div><div v-if="isLearnerWorkspace" class="lesson-navigation"><button type="button" class="secondary-button" :disabled="!previousLesson" @click="previousLesson && watchLesson(previousLesson, false)">Previous Lesson</button><p v-if="nextLessonCandidate && !selected.progress?.is_completed" class="lesson-navigation-help">Watch at least {{ selected.required_watch_percentage ?? 50 }}% of this lesson to unlock the next lesson.</p><p v-else-if="nextLessonCandidate && !selected.realization_submitted" class="lesson-navigation-help">Submit your realization above before proceeding to the next lesson.</p><button type="button" class="primary" :disabled="!nextLesson" @click="nextLesson && watchLesson(nextLesson, false)">Next Lesson</button></div></div></div></section></div>
    <div v-if="promotionWorkspaceOpen" class="promotion-layer"><header><div><p class="eyebrow">PROMOTION WORKSPACE</p><h1>Campaign management</h1></div><a :href="user.role==='admin'||user.role==='super_admin'?'/admin/dashboard':user.role==='member'?'/member/dashboard':'/'">Return to your portal</a></header><PromotionWorkspace /></div>
  </div>
</template>
