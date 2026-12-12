<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { BarChart3, ChevronLeft, ChevronRight } from '@lucide/vue';
import GuideReferralReport from './GuideReferralReport.vue';
import ReportSelector, { type ReportNavigationOption } from './ReportSelector.vue';
import ReportSearchSelect from './ReportSearchSelect.vue';
const props = defineProps<{ memberMode?: boolean; userId?: number }>();

type ReportKey = 'lesson_completion' | 'student_completion' | 'category_progress' | 'realizations' | 'pace_report' | 'transfers' | 'meeting_attendance' | 'batch_meeting_attendance' | 'members';
type ReportRow = Record<string, string | number | null>;
type ReportPage = { data: ReportRow[]; current_page: number; last_page: number; total: number; per_page: number };
type Column = { key: string; label: string; format?: 'pace' | 'target' | 'percentage' | 'date' | 'eligible' | 'transfer' | 'duration' };
const reportOptions: { key: ReportKey; title: string; description: string; columns: Column[] }[] = [
  { key: 'members', title: 'Members', description: 'Member accounts and their invited student counts.', columns: [{ key: 'name', label: 'Member' }, { key: 'email', label: 'Email' }, { key: 'serial_no', label: 'Member serial' }, { key: 'user_group', label: 'Group' }, { key: 'region', label: 'Region' }, { key: 'invited_students', label: 'Invited students' }, { key: 'created_at', label: 'Created', format: 'date' }] },
  { key: 'lesson_completion', title: 'Category lesson completion', description: 'Completions are grouped by the batch active on the completion date. Current assignment is shown separately.', columns: [{ key: 'current_batch_name', label: 'Current batch' }, { key: 'activity_batch_name', label: 'Activity batch' }, { key: 'category_name', label: 'Category' }, { key: 'lesson_title', label: 'Lesson' }, { key: 'completed_students', label: 'Students completed' }, { key: 'latest_completion', label: 'Latest completion', format: 'date' }] },
  { key: 'student_completion', title: 'Student lesson completion', description: 'Completion totals are grouped by the batch active on each completion date. Current assignment is shown separately.', columns: [{ key: 'pseudocode', label: 'Pseudocode header' }, { key: 'current_batch_name', label: 'Current batch' }, { key: 'activity_batch_name', label: 'Activity batch' }, { key: 'student_name', label: 'Student' }, { key: 'pace_group', label: 'Pace group', format: 'pace' }, { key: 'weekly_target', label: 'Weekly target', format: 'target' }, { key: 'completed_lessons', label: 'Lessons completed' }, { key: 'last_completion', label: 'Last completion', format: 'date' }] },
  { key: 'category_progress', title: 'Category student progress', description: 'Progress history follows the learner. Activity batch uses the category start date; current assignment is shown separately.', columns: [{ key: 'pseudocode', label: 'Pseudocode header' }, { key: 'current_batch_name', label: 'Current batch' }, { key: 'activity_batch_name', label: 'Activity batch at category start' }, { key: 'student_name', label: 'Student' }, { key: 'category_name', label: 'Category' }, { key: 'pace_group', label: 'Pace group', format: 'pace' }, { key: 'weekly_target', label: 'Weekly target', format: 'target' }, { key: 'completed_lessons', label: 'Completed' }, { key: 'total_lessons', label: 'Lessons' }, { key: 'progress_percentage', label: 'Progress', format: 'percentage' }, { key: 'last_activity', label: 'Last activity', format: 'date' }] },
  { key: 'realizations', title: 'Realization report', description: 'Submissions are grouped by the batch active on the submission date. Current assignment is shown separately.', columns: [{ key: 'current_batch_name', label: 'Current batch' }, { key: 'activity_batch_name', label: 'Activity batch' }, { key: 'category_name', label: 'Category' }, { key: 'lesson_title', label: 'Lesson' }, { key: 'student_name', label: 'Student' }, { key: 'pseudocode', label: 'Pseudocode' }, { key: 'realization_count', label: 'Submissions' }, { key: 'latest_submission', label: 'Latest submission', format: 'date' }] },
  { key: 'pace_report', title: 'Pace report', description: 'Current automatic pace groups, lifetime lesson progress, and activity in the selected date range.', columns: [{ key: 'student_name', label: 'Student' }, { key: 'student_id', label: 'Student ID' }, { key: 'batch_name', label: 'Current batch' }, { key: 'completed_lessons', label: 'Completed lessons' }, { key: 'progress_percentage', label: 'Progress', format: 'percentage' }, { key: 'pace_status', label: 'Pace group' }, { key: 'period_completed_lessons', label: 'Completed in range' }, { key: 'last_activity', label: 'Last activity in range', format: 'date' }, { key: 'historical_last_activity', label: 'Historical last activity', format: 'date' }] },
  { key: 'transfers', title: 'Transfer analysis', description: 'Category completion, eligibility, and admin-recorded transfers are tracked separately. Batch means the students’ current assignment.', columns: [{ key: 'batch_name', label: 'Current batch' }, { key: 'batch_id', label: 'Batch ID' }, { key: 'student_name', label: 'Student' }, { key: 'pseudocode', label: 'Pseudocode' }, { key: 'pace_group', label: 'Pace group', format: 'pace' }, { key: 'weekly_target', label: 'Weekly target', format: 'target' }, { key: 'category_name', label: 'Completed category' }, { key: 'category_completed_at', label: 'Category completed', format: 'date' }, { key: 'is_transfer_eligible', label: 'Eligibility', format: 'eligible' }, { key: 'is_transferred', label: 'Transfer status', format: 'transfer' }, { key: 'transferred_to_category', label: 'Transferred to' }, { key: 'transferred_at', label: 'Transfer date', format: 'date' }] },
  { key: 'meeting_attendance', title: 'Meeting attendance', description: 'Attendance uses the batch assigned to the meeting occurrence. A matched learner’s current batch is shown separately; unmatched participants remain unassigned for review.', columns: [{ key: 'current_batch_name', label: 'Current batch' }, { key: 'batch_name', label: 'Activity batch' }, { key: 'category_name', label: 'Category' }, { key: 'meeting_title', label: 'Meeting' }, { key: 'occurrence_date', label: 'Occurrence', format: 'date' }, { key: 'meeting_schedule', label: 'Schedule' }, { key: 'student_name', label: 'Student / participant' }, { key: 'participant_name', label: 'Zoom participant name' }, { key: 'pseudocode', label: 'Pseudocode' }, { key: 'attendance_status', label: 'Status' }, { key: 'join_time', label: 'First join', format: 'date' }, { key: 'leave_time', label: 'Last leave', format: 'date' }, { key: 'total_duration_seconds', label: 'Duration', format: 'duration' }, { key: 'number_of_joins', label: 'Joins' }, { key: 'matching_method', label: 'Matching method' }, { key: 'registrant_id', label: 'Zoom registrant ID' }, { key: 'participant_id', label: 'Zoom participant ID' }, { key: 'participant_email', label: 'Participant email' }] },
  { key: 'batch_meeting_attendance', title: 'Batch meeting attendance', description: 'Spreadsheet view of student attendance across meeting occurrences for a selected batch.', columns: [] },
];
const navigationOptions: ReportNavigationOption[] = [
  ...reportOptions.map(report => ({
    key: report.key,
    title: report.title,
    description: report.description,
    group: report.key === 'members' ? 'Accounts and referrals'
      : report.key === 'meeting_attendance' || report.key === 'batch_meeting_attendance' ? 'Meeting attendance'
        : report.key === 'transfers' ? 'Student movement'
          : 'Learning progress',
  })),
  { key: 'guide_referral', title: 'Guide / Referral Report', description: 'Review invited students, current guide assignments, contact details, and category summaries.', group: 'Accounts and referrals' },
];
const memberNavigationOptions: ReportNavigationOption[] = [
  { key: 'category_progress', title: 'Lesson progress', description: 'View your students’ progress through their available categories.', group: 'My reports' },
  { key: 'pace_report', title: 'Pace report', description: 'Monitor current automatic pace groups and your students’ learning activity.', group: 'My reports' },
  { key: 'guide_referral', title: 'My referrals', description: 'Review the students currently attributed to your guide account.', group: 'My reports' },
];
type Category = { id: number; name: string; deleted_at?: string | null };
type Lesson = { id: number; title: string; category_id: number; deleted_at?: string | null };
const activeReport = ref<ReportKey>(props.memberMode ? 'category_progress' : 'lesson_completion'), rows = ref<ReportRow[]>([]), categories = ref<Category[]>([]);
const lessons = ref<Lesson[]>([]), paceGroups = ref<{ value: string; label: string; weekly_target: number }[]>([]);
type AttendanceOccurrenceOption = { uuid: string; started_at: string | null };
type Batch = { id: number; name: string; deleted_at?: string | null; student_count?: number; start_date?: string | null; end_date?: string | null }; type Meeting = { id: number; title: string; batch_id: number | null; occurrence_dates: string[]; occurrences?: AttendanceOccurrenceOption[] };
type BatchOccurrence = { id: number; uuid: string; meeting: string; started_at: string | null; duration_seconds: number; participants_detected: number; synced_at: string | null; sync_status: string; summary: Record<'O'|'X'|'L'|'M'|'Review',number> };
type BatchAttendanceRow = { batch_no: string; id_no: number; student_id: number; student_name: string; gender: string; birthday: string; pseudocode: string; [key: string]: string | number | null };
const batchOccurrences = ref<BatchOccurrence[]>([]), batchAttendanceRows = ref<BatchAttendanceRow[]>([]), selectedBatchName = ref('');
const presentThreshold = ref(80), lateThreshold = ref(45), savingAttendanceSettings = ref(false), recalculatingAttendance = ref(false);
type AttendanceSummary = { occurrence_count: number; matched_count: number; unmatched_count: number; total_duration_seconds: number; batches: { batch_id: number | null; batch_name: string; occurrences: number; matched: number; unmatched: number; duration_seconds: number }[]; meetings: { meeting_id: number; meeting_title: string; batch_name: string; occurrence_date: string; matched: number; unmatched: number; duration_seconds: number }[] };
const batches = ref<Batch[]>([]), meetings = ref<Meeting[]>([]), attendanceSummary = ref<AttendanceSummary | null>(null);
const categoryId = ref(''), lessonId = ref(''), paceGroup = ref(''), paceFilter = ref(''), searchText = ref(''), batchId = ref(''), batchBasis = ref<'current'|'activity'>('activity'), meetingId = ref(''), occurrenceUuid = ref(''), attendanceStatus = ref('all'), dateFrom = ref(''), dateTo = ref(''), page = ref(1), lastPage = ref(1), total = ref(0), perPage = ref(25);
const paceSort = ref('student_name'), paceDirection = ref<'asc'|'desc'>('asc');
const memberGroups = ref<string[]>([]), memberRegions = ref<string[]>([]), memberGroup = ref(''), memberRegion = ref('');
const periodKind = ref(''), periodChoice = ref('');
const loading = ref(false), error = ref(''), notice = ref(''), savingTransferId = ref<number | null>(null), transferTargets = ref<Record<number, string>>({});
const referralReportOpen = ref(false);
const selectedNavigationKey = computed(() => referralReportOpen.value ? 'guide_referral' : activeReport.value);
const visibleNavigationOptions = computed(() => props.memberMode ? memberNavigationOptions : navigationOptions);
const transferSummary = ref<{ eligible_students: number; transferred_students: number; not_transferred_students: number; transfer_rate: number } | null>(null);
const paceSummary = ref<{ total_students: number; pace_a: number; pace_b: number; pace_c: number; pace_d: number; not_started: number; no_access: number; completed: number } | null>(null);
const config = computed(() => reportOptions.find(report => report.key === activeReport.value)!);
const columnPreferences = ref<Record<string, { order: string[]; hidden: string[] }>>({});
const configurableColumns = computed(() => !props.memberMode && ['student_completion', 'category_progress'].includes(activeReport.value));
const orderedColumns = computed(() => {
  const columns = config.value.columns;
  if (!configurableColumns.value) return columns;
  const preference = columnPreferences.value[activeReport.value];
  if (!preference) return columns;
  const byKey = new Map(columns.map(column => [column.key, column]));
  const order = [...preference.order.filter(key => byKey.has(key)), ...columns.map(column => column.key).filter(key => !preference.order.includes(key))];
  return order.map(key => byKey.get(key)!);
});
const visibleColumns = computed(() => {
  if (!configurableColumns.value) return orderedColumns.value;
  const preference = columnPreferences.value[activeReport.value];
  let visible = orderedColumns.value.filter(column => !preference?.hidden.includes(column.key));
  if (!visible.some(column => ['student_name', 'pseudocode'].includes(column.key))) visible = [config.value.columns.find(column => column.key === 'student_name')!, ...visible];
  return visible;
});
const supportsPaceGroup = computed(() => !props.memberMode && ['lesson_completion', 'student_completion', 'category_progress', 'realizations', 'transfers'].includes(activeReport.value));
const supportsPaceFilter = computed(() => activeReport.value === 'pace_report');
const supportsSearch = computed(() => activeReport.value === 'pace_report' || activeReport.value === 'members' || (!props.memberMode && ['lesson_completion', 'student_completion', 'category_progress', 'realizations', 'transfers'].includes(activeReport.value)));
const supportsMemberProfileFilters = computed(() => activeReport.value === 'members');
const selectedMeeting = computed(() => meetings.value.find(meeting => String(meeting.id) === meetingId.value) || null);
const selectedOccurrences = computed(() => selectedMeeting.value?.occurrences || []);
const categorySelectOptions = computed(() => [
  { value: '', label: 'All categories' },
  ...categories.value.map(item => ({ value: String(item.id), label: `${item.name}${item.deleted_at ? ' (Archived)' : ''}` })),
]);
const batchSelectOptions = computed(() => [
  { value: '', label: activeReport.value === 'batch_meeting_attendance' ? 'Choose a batch' : 'All batches' },
  ...(activeReport.value === 'batch_meeting_attendance' ? [] : [{ value: 'none', label: 'No Batch / Unassigned' }]),
  ...batches.value.map(item => ({ value: String(item.id), label: `${item.name}${item.deleted_at ? ' (Archived)' : ''}` })),
]);
const periodTypeOptions = [{ value: '', label: 'No Range Selected' }, { value: 'weekly', label: 'Weekly' }, { value: 'monthly', label: 'Monthly' }, { value: 'yearly', label: 'Yearly' }];
const periodSelectOptions = computed(() => [{ value: '', label: 'No Specific Period' }, ...periodOptions.value.map(item => ({ value: item.value, label: `${item.label} · ${item.from} to ${item.to}` }))]);
const lessonSelectOptions = computed(() => [{ value: '', label: 'All lessons' }, ...lessons.value.map(item => ({ value: String(item.id), label: `${item.title}${item.deleted_at ? ' (Archived)' : ''}` }))]);
const paceSelectOptions = computed(() => [{ value: '', label: 'All Pace Groups' }, ...paceGroups.value.map(item => ({ value: item.value, label: `${item.label} · ${item.weekly_target}/week` })), { value: 'none', label: 'No Pace Group / Unassigned' }]);
const paceFilterOptions = [{ value: '', label: 'All Pace Groups' }, { value: 'A', label: 'Pace A' }, { value: 'B', label: 'Pace B' }, { value: 'C', label: 'Pace C' }, { value: 'D', label: 'Pace D' }, { value: 'not_started', label: 'Not Started' }, { value: 'no_access', label: 'No Access' }];
const meetingSelectOptions = computed(() => [{ value: '', label: 'All meetings' }, ...meetings.value.map(item => ({ value: String(item.id), label: meetingOption(item) }))]);
const occurrenceSelectOptions = computed(() => [{ value: '', label: 'Choose occurrence' }, ...selectedOccurrences.value.map(item => ({ value: item.uuid, label: item.started_at ? new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Manila' }).format(new Date(item.started_at)) : item.uuid }))]);
const attendanceStatusOptions = [{value:'all',label:'All statuses'},{value:'matched',label:'Matched'},{value:'unmatched',label:'Unmatched'}];
const csrf = () => document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content || '';
const selectedBatch = computed(() => batches.value.find(batch => String(batch.id) === batchId.value) || null);
const supportsBatchFiltering = computed(() => activeReport.value === 'pace_report' || (!props.memberMode && ['lesson_completion', 'student_completion', 'category_progress', 'realizations', 'transfers', 'meeting_attendance', 'batch_meeting_attendance'].includes(activeReport.value)));
const supportsBatchPeriods = computed(() => supportsBatchFiltering.value && activeReport.value !== 'pace_report');
const supportsBatchBasis = computed(() => !props.memberMode && ['lesson_completion', 'student_completion', 'category_progress', 'realizations', 'meeting_attendance'].includes(activeReport.value));
const batchBasisOptions = [{ value: 'current', label: 'Current Batch' }, { value: 'activity', label: 'Activity Batch' }];
const batchFilterLabel = computed(() => supportsBatchBasis.value ? `${batchBasis.value === 'current' ? 'Current' : 'Activity'} batch` : ['meeting_attendance', 'batch_meeting_attendance'].includes(activeReport.value) ? 'Activity batch' : 'Current batch');
const periodOptions = computed(() => {
  const batch = selectedBatch.value;
  if (!batch?.start_date || !periodKind.value) return [];
  const todayParts = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(new Date());
  const todayText = `${todayParts.find(part => part.type === 'year')?.value}-${todayParts.find(part => part.type === 'month')?.value}-${todayParts.find(part => part.type === 'day')?.value}`;
  const start = new Date(`${batch.start_date}T00:00:00Z`), today = new Date(`${todayText}T00:00:00Z`);
  const end = batch.end_date ? new Date(`${batch.end_date}T00:00:00Z`) : today;
  const last = end < today ? end : today;
  if (last < start) return [];
  const iso = (date: Date) => date.toISOString().slice(0, 10);
  const bounded = (from: Date, to: Date) => ({ from: iso(from < start ? start : from), to: iso(to > last ? last : to) });
  const options: { value: string; label: string; from: string; to: string }[] = [];
  if (periodKind.value === 'weekly') {
    const recent = new Date(last); recent.setUTCDate(recent.getUTCDate() - 6); const range = bounded(recent, last); options.push({ value: 'recent', label: 'Last 7 days', ...range });
    for (let n = 0, cursor = new Date(start); cursor <= last; n++, cursor.setUTCDate(cursor.getUTCDate() + 7)) { const through = new Date(cursor); through.setUTCDate(through.getUTCDate() + 6); const dates = bounded(cursor, through); options.push({ value: String(n + 1), label: `Week ${n + 1}`, ...dates }); }
  } else if (periodKind.value === 'monthly') {
    const recent = new Date(last); recent.setUTCDate(recent.getUTCDate() - 29); options.push({ value: 'recent', label: 'Last 30 days', ...bounded(recent, last) });
    for (let cursor = new Date(Date.UTC(start.getUTCFullYear(), start.getUTCMonth(), 1)); cursor <= last; cursor.setUTCMonth(cursor.getUTCMonth() + 1)) { const through = new Date(Date.UTC(cursor.getUTCFullYear(), cursor.getUTCMonth() + 1, 0)); if (through < start) continue; options.push({ value: `${cursor.getUTCFullYear()}-${String(cursor.getUTCMonth() + 1).padStart(2, '0')}`, label: new Intl.DateTimeFormat(undefined, { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(cursor), ...bounded(cursor, through) }); }
  } else {
    const recent = new Date(last); recent.setUTCDate(recent.getUTCDate() - 364); options.push({ value: 'recent', label: 'Last 365 days', ...bounded(recent, last) });
    for (let year = start.getUTCFullYear(); year <= last.getUTCFullYear(); year++) options.push({ value: String(year), label: String(year), ...bounded(new Date(Date.UTC(year, 0, 1)), new Date(Date.UTC(year, 11, 31))) });
  }
  return options;
});
function batchChanged() {
  periodKind.value = ''; periodChoice.value = ''; dateFrom.value = ''; dateTo.value = '';
  if (activeReport.value === 'meeting_attendance') { meetingId.value = ''; occurrenceUuid.value = ''; attendanceSummary.value = null; rows.value = []; }
  void load(1);
}
function defaultBatchBasis(report: ReportKey): 'current'|'activity' { return ['student_completion', 'category_progress'].includes(report) ? 'current' : 'activity'; }
function batchBasisChanged() { void load(1); }
function periodTypeChanged() { periodChoice.value = ''; dateFrom.value = ''; dateTo.value = ''; void load(1); }
function applyPeriod() {
  const selected = periodOptions.value.find(option => option.value === periodChoice.value);
  dateFrom.value = selected?.from || ''; dateTo.value = selected?.to || '';
  void load(1);
}
function customDateChanged() { periodChoice.value = ''; }

async function load(targetPage = page.value) {
  loading.value = true; error.value = ''; page.value = targetPage;
  if (activeReport.value === 'meeting_attendance') rows.value = [];
  try {
    if (activeReport.value === 'batch_meeting_attendance') {
      const params = new URLSearchParams({ page: String(page.value), per_page: String(perPage.value) }); if (batchId.value) params.set('batch_id', batchId.value); if (dateFrom.value) params.set('date_from', dateFrom.value); if (dateTo.value) params.set('date_to', dateTo.value);
      const response = await fetch(`/api/admin/batch-attendance?${params}`, { credentials: 'same-origin', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf() } });
      const data = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(data.message || 'Batch attendance report could not be loaded.');
      batches.value = data.batches || []; batchOccurrences.value = data.occurrences || []; batchAttendanceRows.value = data.rows?.data || [];
      page.value = data.rows?.current_page || 1; lastPage.value = data.rows?.last_page || 1; total.value = data.rows?.total || 0; perPage.value = data.rows?.per_page || perPage.value;
      selectedBatchName.value = data.batch?.name || ''; presentThreshold.value = data.settings?.present_threshold ?? 80; lateThreshold.value = data.settings?.late_threshold ?? 45;
      attendanceSummary.value = null; rows.value = []; return;
    }
    const params = new URLSearchParams({ report: activeReport.value, page: String(page.value), per_page: String(perPage.value) });
    if (categoryId.value) params.set('category_id', categoryId.value);
    if (activeReport.value === 'transfers' && lessonId.value) params.set('lesson_id', lessonId.value);
    if (supportsPaceGroup.value && paceGroup.value) params.set('pace_group', paceGroup.value);
    if (supportsPaceFilter.value && paceFilter.value) params.set('pace_filter', paceFilter.value);
    if (supportsPaceFilter.value) { params.set('sort', paceSort.value); params.set('direction', paceDirection.value); }
    if (supportsSearch.value && searchText.value.trim()) params.set('search', searchText.value.trim());
    if (supportsMemberProfileFilters.value && memberGroup.value) params.set('member_group', memberGroup.value);
    if (supportsMemberProfileFilters.value && memberRegion.value) params.set('member_region', memberRegion.value);
    if (batchId.value) params.set('batch_id', batchId.value);
    if (supportsBatchBasis.value) params.set('batch_basis', batchBasis.value);
    if (activeReport.value === 'meeting_attendance' && meetingId.value) params.set('meeting_id', meetingId.value);
    if (activeReport.value === 'meeting_attendance' && occurrenceUuid.value) params.set('occurrence_uuid', occurrenceUuid.value);
    if (activeReport.value === 'meeting_attendance' && attendanceStatus.value !== 'all') params.set('status', attendanceStatus.value);
    if (dateFrom.value) params.set('date_from', dateFrom.value);
    if (dateTo.value) params.set('date_to', dateTo.value);
    const response = await fetch(`${props.memberMode ? '/api/member/reports' : '/api/admin/reports'}?${params}`, { credentials: 'same-origin', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf() } });
    const data = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(data.message || Object.values(data.errors || {}).flat()[0] as string || 'Report could not be loaded.');
    const pageData = data.rows?.data ? data.rows : data.rows;
    rows.value = Array.isArray(pageData) ? pageData : (pageData?.data || []); page.value = pageData?.current_page || 1; lastPage.value = pageData?.last_page || 1; total.value = pageData?.total ?? rows.value.length; perPage.value = pageData?.per_page || perPage.value;
    categories.value = data.filters.categories; lessons.value = data.filters.lessons || []; paceGroups.value = data.filters.pace_groups || [];
    memberGroups.value = data.filters.member_groups || []; memberRegions.value = data.filters.member_regions || [];
    transferSummary.value = data.transfer_summary;
    paceSummary.value = data.summary || null;
    batches.value = data.filters.batches || []; meetings.value = data.filters.meetings || []; attendanceSummary.value = data.attendance_summary || null;
  } catch (caught) { error.value = (caught as Error).message; }
  finally { loading.value = false; }
}
function chooseReport(key: ReportKey) { activeReport.value = key; batchBasis.value = defaultBatchBasis(key); page.value = 1; paceSummary.value = null; void load(1); }
function chooseNavigation(key: string) {
  referralReportOpen.value = key === 'guide_referral';
  if (key !== 'guide_referral' && key !== activeReport.value) chooseReport(key as ReportKey);
}
function applyFilters() { void load(1); }
function clearReportFilters() { categoryId.value = ''; lessonId.value = ''; paceGroup.value = ''; paceFilter.value = ''; memberGroup.value = ''; memberRegion.value = ''; searchText.value = ''; batchId.value = ''; batchBasis.value = defaultBatchBasis(activeReport.value); meetingId.value = ''; occurrenceUuid.value = ''; dateFrom.value = ''; dateTo.value = ''; periodKind.value = ''; periodChoice.value = ''; void load(1); }
function sortPaceBy(key: string) { paceDirection.value = paceSort.value === key && paceDirection.value === 'asc' ? 'desc' : 'asc'; paceSort.value = key; void load(1); }
async function printReport() {
  if (activeReport.value !== 'members') { window.print(); return; }
  const popup = window.open('', '_blank');
  if (!popup) { error.value = 'Allow pop-ups to open the printable report.'; return; }
  try {
    const collected: ReportRow[] = [];
    let current = 1, last = 1;
    do {
      const params = new URLSearchParams({ report: 'members', page: String(current), per_page: '500' });
      if (searchText.value.trim()) params.set('search', searchText.value.trim());
      if (memberGroup.value) params.set('member_group', memberGroup.value);
      if (memberRegion.value) params.set('member_region', memberRegion.value);
      const response = await fetch(`/api/admin/reports?${params}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
      const data = await response.json();
      if (!response.ok) throw new Error(data.message || 'The printable report could not be loaded.');
      collected.push(...(data.rows?.data || [])); last = data.rows?.last_page || 1; current++;
    } while (current <= last);
    const escape = (value: unknown) => String(value ?? '—').replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[char]!);
    const headers = config.value.columns.map(column => `<th>${escape(column.label)}</th>`).join('');
    const body = collected.map(row => `<tr>${config.value.columns.map(column => `<td>${escape(row[column.key] ?? '—')}</td>`).join('')}</tr>`).join('');
    popup.document.write(`<!doctype html><html><head><title>Members report</title><style>body{font:12px Arial,sans-serif;padding:20px}h1{font-size:18px}table{border-collapse:collapse;width:100%}th,td{border:1px solid #aaa;padding:6px;text-align:left}th{background:#eee}@media print{body{padding:0}}</style></head><body><h1>Members report</h1><p>${collected.length} members · ${escape(memberGroup.value || 'All Groups')} · ${escape(memberRegion.value || 'All Regions')}</p><table><thead><tr>${headers}</tr></thead><tbody>${body}</tbody></table><script>window.onload=()=>window.print()<\/script></body></html>`);
    popup.document.close();
  } catch (caught) { popup.close(); error.value = (caught as Error).message; }
}
async function recordTransfer(row: ReportRow) {
  const toCategory = transferTargets.value?.[Number(row.id)];
  if (!toCategory) { error.value = 'Choose a destination category to record the transfer.'; return; }
  savingTransferId.value = Number(row.id); error.value = '';
  try {
    const response = await fetch('/api/admin/transfers', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() }, body: JSON.stringify({ student_id: row.student_id, from_category_id: row.category_id, to_category_id: toCategory }) });
    const body = await response.json();
    if (!response.ok) throw new Error(body.message || Object.values(body.errors || {}).flat()[0] as string || 'Transfer could not be recorded.');
    await load(page.value);
  } catch (caught) { error.value = (caught as Error).message; }
  finally { savingTransferId.value = null; }
}
function changeCategory() { lessonId.value = ''; void applyFilters(); }
function resetMeetingSelection() { meetingId.value = ''; occurrenceUuid.value = ''; attendanceSummary.value = null; rows.value = []; void applyFilters(); }
function meetingChanged() { occurrenceUuid.value = ''; attendanceSummary.value = null; rows.value = []; void applyFilters(); }
function occurrenceChanged() { page.value = 1; rows.value = []; void load(1); }
async function saveAttendanceSettings() {
  savingAttendanceSettings.value = true; error.value = '';
  try {
    const response = await fetch('/api/admin/batch-attendance/settings', { method: 'PUT', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() }, body: JSON.stringify({ present_threshold: presentThreshold.value, late_threshold: lateThreshold.value }) });
    const data = await response.json(); if (!response.ok) throw new Error(data.message || Object.values(data.errors || {}).flat()[0] as string || 'Thresholds could not be saved.');
    notice.value = data.message; await load(page.value);
  } catch (caught) { error.value = (caught as Error).message; }
  finally { savingAttendanceSettings.value = false; }
}
async function recalculateAttendance() {
  recalculatingAttendance.value = true; error.value = '';
  try {
    const response = await fetch('/api/admin/batch-attendance/recalculate', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() }, body: JSON.stringify(batchId.value ? { batch_id: Number(batchId.value) } : {}) });
    const data = await response.json(); if (!response.ok) throw new Error(data.message || 'Attendance could not be recalculated.');
    notice.value = data.message; await load(page.value);
  } catch (caught) { error.value = (caught as Error).message; }
  finally { recalculatingAttendance.value = false; }
}
async function markMakeup(occurrence: BatchOccurrence, row: BatchAttendanceRow) {
  error.value = '';
  try {
    const response = await fetch(`/api/admin/batch-attendance/${occurrence.id}/students/${row.student_id}`, { method: 'PUT', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() }, body: JSON.stringify({ attendance_code: 'M' }) });
    const data = await response.json(); if (!response.ok) throw new Error(data.message || 'Attendance could not be updated.');
    await load(page.value);
  } catch (caught) { error.value = (caught as Error).message; }
}
function display(row: ReportRow, column: Column): string {
  const value = row[column.key];
  if (value === null || value === undefined || value === '') return '—';
  if (column.key === 'pace_status') return ({ pace_A: 'Pace A', pace_B: 'Pace B', pace_C: 'Pace C', pace_D: 'Pace D', not_started: 'Not Started', no_access: 'No Access', not_grouped: 'Not Yet Grouped' } as Record<string,string>)[String(value)] || String(value);
  if (column.format === 'pace') return `Group ${value}`;
  if (column.format === 'target') return `${value} lessons / week`;
  if (column.format === 'percentage') return `${value}%`;
  if (column.format === 'duration') { const seconds = Number(value); return `${Math.floor(seconds / 3600)}:${String(Math.floor(seconds % 3600 / 60)).padStart(2, '0')}:${String(seconds % 60).padStart(2, '0')}`; }
  if (column.format === 'eligible') return Number(value) === 1 ? 'Eligible' : 'Not eligible';
  if (column.format === 'transfer') return Number(value) === 1 ? 'Transferred' : 'Not transferred';
  if (column.format === 'date') return new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Manila' }).format(new Date(String(value)));
  return String(value);
}
function meetingOption(meeting: Meeting): string {
  return meeting.title;
}
function codeMeaning(code: string) { return ({ O: 'Present', X: 'Absent', L: 'Late', M: 'Make-up / Catch-up', Review: 'For Review' } as Record<string,string>)[code] || code; }
function occurrenceCount(occurrence: BatchOccurrence, code: string) { return occurrence.summary[code as keyof BatchOccurrence['summary']] ?? 0; }
async function downloadReport(format: 'xlsx' | 'csv') {
  const params = new URLSearchParams({ report: activeReport.value, format });
  if (activeReport.value === 'batch_meeting_attendance') {
    const exportParams = new URLSearchParams({ format }); if (batchId.value) exportParams.set('batch_id', batchId.value); if (dateFrom.value) exportParams.set('date_from', dateFrom.value); if (dateTo.value) exportParams.set('date_to', dateTo.value);
    try { const response = await fetch(`/api/admin/batch-attendance?${exportParams}`, { credentials: 'same-origin', headers: { Accept: format === 'csv' ? 'text/csv' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' } }); if (!response.ok) throw new Error(`${format === 'csv' ? 'CSV' : 'Excel'} report could not be downloaded. Please try again.`); const blob = await response.blob(); const link = document.createElement('a'); link.href = URL.createObjectURL(blob); link.download = "batch-meeting-attendance." + format; link.click(); setTimeout(() => URL.revokeObjectURL(link.href), 1000); } catch (caught) { error.value = (caught as Error).message; } return;
  }
  if (categoryId.value) params.set('category_id', categoryId.value);
  if (activeReport.value === 'transfers' && lessonId.value) params.set('lesson_id', lessonId.value);
  if (supportsPaceGroup.value && paceGroup.value) params.set('pace_group', paceGroup.value);
  if (supportsPaceFilter.value && paceFilter.value) params.set('pace_filter', paceFilter.value);
  if (supportsPaceFilter.value) { params.set('sort', paceSort.value); params.set('direction', paceDirection.value); }
  if (supportsSearch.value && searchText.value.trim()) params.set('search', searchText.value.trim());
  if (supportsMemberProfileFilters.value && memberGroup.value) params.set('member_group', memberGroup.value);
  if (supportsMemberProfileFilters.value && memberRegion.value) params.set('member_region', memberRegion.value);
  if (configurableColumns.value) params.set('columns', visibleColumns.value.map(column => column.key).join(','));
  if (batchId.value) params.set('batch_id', batchId.value);
  if (supportsBatchBasis.value) params.set('batch_basis', batchBasis.value);
  if (activeReport.value === 'meeting_attendance' && meetingId.value) params.set('meeting_id', meetingId.value);
  if (activeReport.value === 'meeting_attendance' && occurrenceUuid.value) params.set('occurrence_uuid', occurrenceUuid.value);
  if (activeReport.value === 'meeting_attendance' && attendanceStatus.value !== 'all') params.set('status', attendanceStatus.value);
  if (dateFrom.value) params.set('date_from', dateFrom.value); if (dateTo.value) params.set('date_to', dateTo.value);
  try { const response = await fetch(`${props.memberMode ? '/api/member/reports' : '/api/admin/reports'}?${params}`, { credentials: 'same-origin', headers: { Accept: format === 'csv' ? 'text/csv' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' } }); if (!response.ok) throw new Error(`${format === 'csv' ? 'CSV' : 'Excel'} report could not be downloaded. Please try again.`); const blob = await response.blob(); const link = document.createElement('a'); link.href = URL.createObjectURL(blob); link.download = activeReport.value + "." + format; link.click(); setTimeout(() => URL.revokeObjectURL(link.href), 1000); } catch (caught) { error.value = (caught as Error).message; }
}
function columnStorageKey(report: string) { return `admin-report-columns:${props.userId ?? 'shared'}:${report}`; }
function persistColumnPreference(report: string) {
  try { localStorage.setItem(columnStorageKey(report), JSON.stringify(columnPreferences.value[report])); } catch { /* Browser storage may be disabled; the current view still works. */ }
}
function toggleColumn(key: string, visible: boolean) {
  const report = activeReport.value, columns = reportOptions.find(item => item.key === report)!.columns;
  const current = columnPreferences.value[report] || { order: columns.map(column => column.key), hidden: [] };
  const hidden = visible ? current.hidden.filter(item => item !== key) : [...new Set([...current.hidden, key])];
  columnPreferences.value = { ...columnPreferences.value, [report]: { order: current.order, hidden } };
  persistColumnPreference(report);
}
function moveColumn(key: string, offset: -1 | 1) {
  const report = activeReport.value, columns = reportOptions.find(item => item.key === report)!.columns;
  const current = columnPreferences.value[report] || { order: columns.map(column => column.key), hidden: [] };
  const order = [...current.order.filter(item => columns.some(column => column.key === item)), ...columns.map(column => column.key).filter(item => !current.order.includes(item))];
  const index = order.indexOf(key), next = index + offset;
  if (index < 0 || next < 0 || next >= order.length) return;
  [order[index], order[next]] = [order[next], order[index]];
  columnPreferences.value = { ...columnPreferences.value, [report]: { order, hidden: current.hidden } };
  persistColumnPreference(report);
}
function restoreColumns() {
  const report = activeReport.value;
  const next = { ...columnPreferences.value }; delete next[report]; columnPreferences.value = next;
  try { localStorage.removeItem(columnStorageKey(report)); } catch { /* Defaults are applied in memory. */ }
}
function loadColumnPreferences() {
  if (!props.userId) return;
  for (const report of ['student_completion', 'category_progress']) {
    try {
      const raw = localStorage.getItem(columnStorageKey(report)); if (!raw) continue;
      const parsed = JSON.parse(raw), allowed = reportOptions.find(item => item.key === report)!.columns.map(column => column.key);
      const readKeys = (value: unknown): string[] => Array.isArray(value)
        ? value.filter((key): key is string => typeof key === 'string' && allowed.includes(key)) : [];
      const order = readKeys(parsed.order), hidden = readKeys(parsed.hidden);
      columnPreferences.value[report] = { order: [...new Set(order)], hidden: [...new Set(hidden)] };
    } catch { try { localStorage.removeItem(columnStorageKey(report)); } catch { /* Ignore unavailable storage. */ } }
  }
}
onMounted(() => { if (props.memberMode) activeReport.value = 'category_progress'; loadColumnPreferences(); void load(1); });
</script>

<template>
  <section class="admin-reports-page">
    <ReportSelector :model-value="selectedNavigationKey" :options="visibleNavigationOptions" @update:model-value="chooseNavigation" />
    <GuideReferralReport v-if="referralReportOpen" :member-mode="props.memberMode" />
    <div v-else class="reports-panel">
      <div class="report-heading"><div><p class="eyebrow">ADMIN REPORTS</p><h2>{{ config.title }}</h2><p>{{ config.description }}</p><p v-if="supportsBatchFiltering && batchId && batchId !== 'none'">{{ batchFilterLabel }}: {{ selectedBatch?.name || 'Selected batch' }} · Period type: {{ periodKind || 'None' }} · Reporting period: {{ periodChoice ? (periodOptions.find(option => option.value === periodChoice)?.label || 'Custom dates') : 'None' }}<template v-if="dateFrom || dateTo"> · {{ dateFrom || 'Batch start' }} to {{ dateTo || 'Ongoing' }}</template></p></div><span class="report-record-count">{{ total }} records</span></div>
      <div v-if="activeReport !== 'batch_meeting_attendance'" class="report-filters">
        <label v-if="activeReport !== 'pace_report'" class="report-filter-category">Category<ReportSearchSelect v-model="categoryId" :options="categorySelectOptions" @change="activeReport === 'transfers' ? changeCategory() : activeReport === 'meeting_attendance' ? resetMeetingSelection() : applyFilters()" /></label>
        <label v-if="supportsBatchFiltering" class="report-filter-batch">{{ batchFilterLabel }}<ReportSearchSelect v-model="batchId" :options="batchSelectOptions" @change="batchChanged" /></label><label v-if="supportsBatchBasis" class="report-filter-basis">Batch Filter Based On<ReportSearchSelect v-model="batchBasis" :options="batchBasisOptions" @change="batchBasisChanged" /></label>
        <template v-if="supportsBatchPeriods"><label>Period type<ReportSearchSelect v-model="periodKind" :options="periodTypeOptions" :disabled="!selectedBatch?.start_date" @change="periodTypeChanged" /></label><label v-if="periodKind">Specific period<ReportSearchSelect v-model="periodChoice" :options="periodSelectOptions" :disabled="!selectedBatch?.start_date" @change="applyPeriod" /></label><small v-if="batchId && batchId !== 'none' && !selectedBatch?.start_date" class="wide-field">This batch has no Start Date yet. Add its Batch Start Date before choosing reporting periods.</small><small v-if="!batchId" class="wide-field">Choose a batch to enable its weekly, monthly, and yearly reporting periods.</small></template>
        <label v-if="activeReport === 'transfers'">Lesson<ReportSearchSelect v-model="lessonId" :options="lessonSelectOptions" :disabled="!categoryId" @change="applyFilters" /></label><label v-if="supportsPaceGroup">Pace group<ReportSearchSelect v-model="paceGroup" :options="paceSelectOptions" @change="applyFilters" /></label><label v-if="supportsPaceFilter">Pace filter<ReportSearchSelect v-model="paceFilter" :options="paceFilterOptions" @change="applyFilters" /></label>
        <label v-if="supportsMemberProfileFilters">Group<select v-model="memberGroup" @change="applyFilters"><option value="">All Groups</option><option value="none">Unassigned</option><option v-for="group in memberGroups" :key="group" :value="group">{{ group }}</option></select></label><label v-if="supportsMemberProfileFilters">Region<select v-model="memberRegion" @change="applyFilters"><option value="">All Regions</option><option value="none">Unassigned</option><option v-for="region in memberRegions" :key="region" :value="region">{{ region }}</option></select></label>
        <label v-if="supportsSearch" class="report-search-filter">Search report<input v-model="searchText" type="search" placeholder="Search student name, email, or ID" @input="applyFilters"></label>
        <label v-if="activeReport === 'meeting_attendance'" class="report-filter-meeting">Meeting<ReportSearchSelect v-model="meetingId" :options="meetingSelectOptions" @change="meetingChanged" /></label><label v-if="activeReport === 'meeting_attendance' && meetingId && selectedOccurrences.length" class="report-filter-occurrence">Occurrence<ReportSearchSelect v-model="occurrenceUuid" :options="occurrenceSelectOptions" @change="occurrenceChanged" /></label><label v-if="activeReport === 'meeting_attendance'">Attendance status<ReportSearchSelect v-model="attendanceStatus" :options="attendanceStatusOptions" @change="applyFilters" /></label>
        <label v-if="activeReport !== 'members'">From<input v-model="dateFrom" type="date" @input="customDateChanged"></label><label v-if="activeReport !== 'members'">To<input v-model="dateTo" type="date" :min="dateFrom || undefined" @input="customDateChanged"></label><button class="primary" @click="applyFilters">Apply filters</button><button class="secondary-button" @click="downloadReport('xlsx')">Download Excel</button><button class="secondary-button" @click="downloadReport('csv')">Download CSV</button><button v-if="activeReport === 'pace_report' || activeReport === 'members'" class="secondary-button" @click="printReport">Print</button><button class="secondary-button" @click="clearReportFilters">Clear filters</button>
      </div>
      <details v-if="configurableColumns" class="report-column-settings"><summary>Columns</summary><div class="report-column-list"><p class="muted">Keep at least one student identifier visible.</p><div v-for="(column,index) in orderedColumns" :key="column.key" class="report-column-setting"><label><input type="checkbox" :checked="!columnPreferences[activeReport]?.hidden.includes(column.key)" :disabled="!columnPreferences[activeReport]?.hidden.includes(column.key) && ['student_name','pseudocode'].includes(column.key) && visibleColumns.filter(item => ['student_name','pseudocode'].includes(item.key)).length === 1 && visibleColumns.some(item => item.key === column.key)" @change="toggleColumn(column.key, ($event.target as HTMLInputElement).checked)">{{ column.label }}</label><div><button type="button" :disabled="index === 0" :aria-label="`Move ${column.label} earlier`" @click="moveColumn(column.key,-1)">Move up</button><button type="button" :disabled="index === orderedColumns.length-1" :aria-label="`Move ${column.label} later`" @click="moveColumn(column.key,1)">Move down</button></div></div><button type="button" class="secondary-button" @click="restoreColumns">Restore defaults</button></div></details>
      <div v-if="activeReport === 'batch_meeting_attendance'" class="batch-attendance-controls"><label>Batch<ReportSearchSelect v-model="batchId" :options="batchSelectOptions" @change="batchChanged" /></label><label>Period type<ReportSearchSelect v-model="periodKind" :options="periodTypeOptions" :disabled="!selectedBatch?.start_date" @change="periodTypeChanged" /></label><label v-if="periodKind">Specific period<ReportSearchSelect v-model="periodChoice" :options="periodSelectOptions" :disabled="!selectedBatch?.start_date" @change="applyPeriod" /></label><small v-if="batchId && !selectedBatch?.start_date" class="wide-field">This batch has no Start Date yet. Add its Batch Start Date before choosing reporting periods.</small><label>Present threshold (%)<input v-model.number="presentThreshold" type="number" min="1" max="100"></label><label>Late threshold (%)<input v-model.number="lateThreshold" type="number" min="0" max="99"></label><button class="primary" :disabled="savingAttendanceSettings" @click="saveAttendanceSettings">{{ savingAttendanceSettings ? 'Saving…' : 'Save thresholds' }}</button><button class="secondary-button" :disabled="recalculatingAttendance || !batchId" @click="recalculateAttendance">{{ recalculatingAttendance ? 'Recalculating…' : 'Recalculate attendance' }}</button><button class="secondary-button" :disabled="!batchId" @click="downloadReport('xlsx')">Export spreadsheet</button><button class="secondary-button" @click="downloadReport('csv')">Export CSV</button><p>Changing thresholds does not alter existing codes. Use Recalculate attendance to explicitly update this batch.</p></div>
      <div v-if="notice" class="category-notice" role="status">{{ notice }}</div>      <div v-if="transferSummary && activeReport === 'transfers'" class="transfer-summary"><article><span>Eligible students</span><b>{{ transferSummary.eligible_students }}</b></article><article><span>Transferred students</span><b>{{ transferSummary.transferred_students }}</b></article><article><span>Not transferred</span><b>{{ transferSummary.not_transferred_students }}</b></article><article><span>Transfer rate</span><b>{{ transferSummary.transfer_rate }}%</b></article></div>
      <div v-if="attendanceSummary" class="transfer-summary"><article><span>Occurrences</span><b>{{ attendanceSummary.occurrence_count }}</b></article><article><span>Matched participants</span><b>{{ attendanceSummary.matched_count }}</b></article><article><span>Unmatched participants</span><b>{{ attendanceSummary.unmatched_count }}</b></article><article><span>Total duration</span><b>{{ display({ total_duration_seconds: attendanceSummary.total_duration_seconds }, { key: 'total_duration_seconds', label: 'Duration', format: 'duration' }) }}</b></article></div>
      <div v-if="attendanceSummary?.meetings.length && occurrenceUuid" class="attendance-summary-table"><h3>Meeting occurrence summaries</h3><div class="report-table-wrap"><table class="report-table"><thead><tr><th>Batch</th><th>Meeting</th><th>Occurrence</th><th>Matched</th><th>Unmatched</th><th>Attendance duration</th></tr></thead><tbody><tr v-for="(item, index) in attendanceSummary.meetings" :key="`${item.meeting_id}-${index}`"><td>{{ item.batch_name }}</td><td>{{ item.meeting_title }}</td><td>{{ item.occurrence_date ? new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Manila' }).format(new Date(String(item.occurrence_date))) : '—' }}</td><td>{{ item.matched }}</td><td>{{ item.unmatched }}</td><td>{{ display({ total_duration_seconds: item.duration_seconds }, { key: 'total_duration_seconds', label: 'Duration', format: 'duration' }) }}</td></tr></tbody></table></div></div>
      <div v-if="attendanceSummary?.batches.length" class="attendance-summary-table"><h3>Batch summaries</h3><div class="report-table-wrap"><table class="report-table"><thead><tr><th>Batch</th><th>Occurrences</th><th>Matched</th><th>Unmatched</th><th>Attendance duration</th></tr></thead><tbody><tr v-for="item in attendanceSummary.batches" :key="String(item.batch_id ?? 'none')"><td>{{ item.batch_name }}</td><td>{{ item.occurrences }}</td><td>{{ item.matched }}</td><td>{{ item.unmatched }}</td><td>{{ display({ total_duration_seconds: item.duration_seconds }, { key: 'total_duration_seconds', label: 'Duration', format: 'duration' }) }}</td></tr></tbody></table></div></div>
      <p v-if="error" class="student-error" role="alert">{{ error }}</p>
      <div v-if="activeReport === 'batch_meeting_attendance' && batchId" class="batch-attendance-report"><p class="attendance-legend"><b>Legend:</b> O Present · X Absent · L Late · M Make-up / Catch-up · For Review</p><div class="report-table-wrap batch-attendance-table-wrap"><table class="report-table batch-attendance-table"><thead><tr><th>Batch No.</th><th>ID No.</th><th>Name</th><th>Gender</th><th>Birthday</th><th>Pseudocode</th><th v-for="occurrence in batchOccurrences" :key="occurrence.id">{{ occurrence.started_at ? new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Manila' }).format(new Date(occurrence.started_at)) : occurrence.uuid }}</th></tr></thead><tbody><tr v-for="code in ['O','X','L','M','Review']" :key="`summary-${code}`" class="attendance-summary-row"><td colspan="6"><strong>{{ code }}</strong> · {{ codeMeaning(code) }}</td><td v-for="occurrence in batchOccurrences" :key="occurrence.id">{{ occurrenceCount(occurrence, code) }}</td></tr><tr v-for="row in batchAttendanceRows" :key="row.student_id"><td>{{ row.batch_no }}</td><td>{{ row.id_no }}</td><td>{{ row.student_name }}</td><td>{{ row.gender }}</td><td>{{ row.birthday }}</td><td>{{ row.pseudocode }}</td><td v-for="occurrence in batchOccurrences" :key="occurrence.id" class="attendance-code-cell"><strong>{{ row[`occurrence_${occurrence.id}`] || '—' }}</strong><button type="button" :disabled="row[`occurrence_${occurrence.id}`] === 'M'" @click="markMakeup(occurrence,row)">Mark M</button></td></tr></tbody></table><p v-if="!batchOccurrences.length" class="category-empty-state">No meeting occurrences have been synced for this batch yet.</p><p v-else-if="!batchAttendanceRows.length" class="category-empty-state">No students are registered in this batch.</p></div></div>
      <div v-else-if="activeReport === 'batch_meeting_attendance'" class="category-empty-state">Choose a batch to view its meeting attendance.</div>
      <template v-else><div v-if="activeReport === 'pace_report' && paceSummary" class="pace-report-summary"><article><span>Total Students</span><b>{{ paceSummary.total_students }}</b></article><article><span>Pace A</span><b>{{ paceSummary.pace_a }}</b></article><article><span>Pace B</span><b>{{ paceSummary.pace_b }}</b></article><article><span>Pace C</span><b>{{ paceSummary.pace_c }}</b></article><article><span>Pace D</span><b>{{ paceSummary.pace_d }}</b></article><article><span>Not Started</span><b>{{ paceSummary.not_started }}</b></article><article><span>No Access</span><b>{{ paceSummary.no_access }}</b></article><article><span>Completed</span><b>{{ paceSummary.completed }}</b></article></div><div v-if="loading" class="category-empty-state">Loading report…</div><div v-else-if="activeReport === 'meeting_attendance' && !occurrenceUuid" class="category-empty-state">{{ meetingId && !selectedOccurrences.length ? 'No occurrences are available for this meeting.' : meetings.length ? 'Select a meeting and occurrence to display attendance details. Batch summaries remain available above.' : 'No meeting occurrences are available yet.' }}</div><div v-else-if="!rows.length" class="category-empty-state">No records match these filters.</div>
      <div v-else class="report-table-wrap"><table class="report-table"><thead><tr><th v-for="column in visibleColumns" :key="column.key"><button v-if="activeReport === 'pace_report' && ['student_name','completed_lessons','progress_percentage','last_activity','pace_status'].includes(column.key)" class="pace-sort-button" @click="sortPaceBy(column.key)">{{ column.label }}{{ paceSort === column.key ? (paceDirection === 'asc' ? ' ↑' : ' ↓') : '' }}</button><template v-else>{{ column.label }}</template></th><th v-if="activeReport === 'transfers'">Action</th></tr></thead><tbody><tr v-for="(row, index) in rows" :key="String(row.id ?? row.student_id ?? row.lesson_id ?? index)"><td v-for="column in visibleColumns" :key="column.key">{{ display(row, column) }}</td><td v-if="activeReport === 'transfers'"><div v-if="!Number(row.transfer_id)" class="transfer-record-action"><select v-model="transferTargets[Number(row.id)]" :aria-label="`Destination category for ${row.student_name}`"><option value="">Choose destination</option><option v-for="category in categories.filter(item => item.id !== Number(row.category_id))" :key="category.id" :value="String(category.id)">{{ category.name }}</option></select><button class="category-action" :disabled="savingTransferId === Number(row.id)" @click="recordTransfer(row)">{{ savingTransferId === Number(row.id) ? 'Saving…' : 'Record transfer' }}</button></div><span v-else class="category-state available">Recorded</span></td></tr></tbody></table></div></template>      <div class="lesson-pagination"><span>{{ total }} records · {{ total ? (page - 1) * perPage + 1 : 0 }}–{{ Math.min(page * perPage, total) }} shown</span><label>Rows <select v-model.number="perPage" @change="load(1)"><option :value="25">25</option><option :value="50">50</option><option :value="100">100</option><option :value="500">500</option></select></label><button class="secondary-button" :disabled="page <= 1 || loading" @click="load(page - 1)"><ChevronLeft :size="15" /> Previous</button><span>Page {{ page }} of {{ lastPage }}</span><button class="secondary-button" :disabled="page >= lastPage || loading" @click="load(page + 1)">Next <ChevronRight :size="15" /></button></div>
      <p class="report-pagination-note"><BarChart3 :size="14" /> Reports are shown 25 rows at a time. Excel downloads include every result matching the selected filters.</p>
    </div>
  </section>
</template>
