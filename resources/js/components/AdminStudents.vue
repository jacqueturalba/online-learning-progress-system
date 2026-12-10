<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { Check, ChevronLeft, ChevronRight, Clock3, ExternalLink, Eye, Search, UserRound, X } from '@lucide/vue';
import ReportSearchSelect from './ReportSearchSelect.vue';

type PaceOption = { value: string; label: string; weekly_target: number; minimum_completed_lessons: number | null; measurement_period: 'weekly' | 'monthly' };
type Referrer = { id: number; name: string; email: string; role: 'admin'|'member'|'super_admin'; serial_no: string|null; user_group?: string|null; region?: string|null };
type ReferralCampaign = { id: number; name: string; category: string; source: string; is_active: boolean; owner_name?: string|null; owner_email?: string|null };
type StudentRow = {
  id: number; name: string; email: string; pseudocode: string; referrer: Referrer|null; referral_campaign: ReferralCampaign|null; pace_group: string | null; weekly_target: number; pace_completed_count: number; measurement_period: 'weekly'|'monthly'; is_active: boolean; registered_at: string;
  current_category: { id: number; name: string; is_active: boolean; is_archived: boolean } | null;
  progress: { completed_lessons: number; total_lessons: number; percentage: number }; enrollment_status?: string; enrollment_submitted_at?: string|null;
};
type StudentPage = { data: StudentRow[]; current_page: number; last_page: number; total: number; from:number|null; to:number|null; per_page:number };
type StudentDetails = {
  id: number; real_name: string; email: string; pseudocode: string; referrer: Referrer|null; referral_campaign: ReferralCampaign|null; pace_group: string | null; weekly_target: number; pace_completed_count: number; measurement_period: 'weekly'|'monthly'; is_active: boolean; registered_at: string; who_invited?: string|null;
  personal_information: { real_name: string; email: string; country?:string|null; address?:string|null; phone_country_code?:string|null; phone_number?:string|null; who_invited?:string|null };
  current_category: HistoryCategory | null;
  zoom_batch: { batch_id: number; batch_name: string; topic: string | null; scheduled_at: string | null; recurrence: Record<string, unknown> | null; registration_status: string; join_url: string | null; registration_error: string | null } | null;
  learning_history: HistoryCategory[];
};
type HistoryCategory = {
  id: number; name: string; is_active: boolean; is_archived: boolean; completed_at: string | null; completed_lessons: number; total_lessons: number; progress_percentage: number;
  lessons: { id: number; title: string; is_published: boolean; is_completed: boolean; progress_percentage: number; last_watched_at: string | null }[];
};
type CategoryOption = { id: number; name: string; is_active: boolean; deleted_at: string | null };
type BatchOption = { id: number; name: string; deleted_at: string | null };

const csrf = () => document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content || '';
const students = ref<StudentPage | null>(null), categories = ref<CategoryOption[]>([]), paceGroups = ref<PaceOption[]>([]), batches = ref<BatchOption[]>([]), guideGroups = ref<string[]>([]), guideRegions = ref<string[]>([]);
const referrers=ref<Referrer[]>([]), referralCampaigns=ref<ReferralCampaign[]>([]), perPage=ref(25), chosenReferrer=ref(''), selectedReferrerId=ref(''), selectedCampaignId=ref(''), referralSaving=ref(false), referralNotice=ref('');
const search = ref(''), categoryId = ref(''), paceGroup = ref(''), batchId = ref(''), guideGroup = ref(''), guideRegion = ref('');
const loading = ref(false), error = ref(''), detailLoading = ref(false), detailError = ref(''), selectedStudent = ref<StudentDetails | null>(null);
const historyDeletionWarning = ref(''), permanentDeleteOpen = ref(false), permanentDeletePhrase = ref(''), permanentDeleting = ref(false), studentDeleteNotice = ref('');
const updatingPassword = ref(false), resettingPassword = ref(false), passwordNotice = ref('');
const editingProfile = ref(false), savingProfile = ref(false), profileDraft = ref({real_name:'',email:'',country:'',address:'',phone_country_code:'',phone_number:'',who_invited:''});
const targetDrafts = ref<Record<string, number | null>>({}), measurementPeriod = ref<'weekly'|'monthly'>('weekly'), savingTargets = ref(false), targetNotice = ref(''), targetError = ref('');
let searchTimer: ReturnType<typeof setTimeout> | undefined;

const currentStudents = computed(() => students.value?.data ?? []);
const campaignOptions = computed(() => referralCampaigns.value.map(campaign => ({ value: String(campaign.id), label: `${campaign.name} · ${campaign.owner_name || 'Unknown owner'} (${campaign.owner_email || 'No email'}) · ${campaign.category}/${campaign.source}${campaign.is_active ? '' : ' · Inactive'}` })));
const selectedIds=ref<number[]>([]), enrollmentSetting=ref({enabled:false,category_id:null as number|null,lesson_number:0}), studentRequirement=ref({enabled:false,category_id:null as number|null,lesson_number:0}), settingNotice=ref(''), settingError=ref(''), reviewForms=ref<any[]>([]), reviewStudentId=ref<number|null>(null), selectedRevision=ref<number|null>(null), revisionReason=ref('');
const allSelected=computed(()=>currentStudents.value.length>0&&currentStudents.value.every(s=>selectedIds.value.includes(s.id)));
const paceLabel = (value: string | null) => value ? paceGroups.value.find(option => option.value === value)?.label ?? `Group ${value}` : 'Not Yet Grouped';
const periodLabel = (value: 'weekly'|'monthly') => value === 'monthly' ? 'this month' : 'this week';
function csrfHeaders() { return { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() }; }

async function loadStudents(page = 1) {
  loading.value = true;
  error.value = '';
  try {
    const params = new URLSearchParams({ page: String(page), per_page: String(perPage.value) });
    if (search.value.trim()) params.set('search', search.value.trim());
    if (categoryId.value) params.set('category_id', categoryId.value);
    if (paceGroup.value) params.set('pace_group', paceGroup.value);
    if (batchId.value) params.set('batch_id', batchId.value);
    if (guideGroup.value) params.set('guide_group', guideGroup.value);
    if (guideRegion.value) params.set('guide_region', guideRegion.value);
    const response = await fetch(`/api/admin/students?${params}`, { credentials: 'same-origin', headers: csrfHeaders() });
    const body = await response.json();
    if (!response.ok) throw new Error(body.message || 'Student list could not be loaded.');
    students.value = body.students;
    categories.value = body.categories;
    paceGroups.value = body.pace_groups;
    batches.value = body.batches || [];
    guideGroups.value = body.guide_groups || [];
    guideRegions.value = body.guide_regions || [];
    referrers.value = body.referrers || [];
    referralCampaigns.value = body.campaigns || [];
    targetDrafts.value = Object.fromEntries(paceGroups.value.map(group => [group.value, group.minimum_completed_lessons]));
    measurementPeriod.value = paceGroups.value[0]?.measurement_period ?? 'weekly';
    selectedIds.value=[];
  } catch (caught) {
    error.value = (caught as Error).message;
  } finally {
    loading.value = false;
  }
}
async function assignSelectedReferrer() {
  if (!selectedIds.value.length || referralSaving.value) return;
  const target = chosenReferrer.value ? referrers.value.find(item => String(item.id) === chosenReferrer.value) : null;
  const names = currentStudents.value.filter(item => selectedIds.value.includes(item.id)).map(item => item.name);
  const intended = target ? `${target.name} (${target.role})` : 'no assigned referrer';
  if (!window.confirm(`Update ${names.length} selected student(s) to ${intended}?\n\n${names.slice(0, 12).join(', ')}${names.length > 12 ? `, and ${names.length - 12} more` : ''}`)) return;
  referralSaving.value=true; error.value=''; referralNotice.value='';
  try { const r=await fetch('/api/admin/students/referrers/bulk',{method:'PUT',credentials:'same-origin',headers:csrfHeaders(),body:JSON.stringify({student_ids:selectedIds.value,referrer_id:chosenReferrer.value ? Number(chosenReferrer.value) : null})}); const b=await r.json(); if(!r.ok)throw new Error(b.message||Object.values(b.errors||{}).flat()[0] as string||'Referral assignments could not be updated.'); referralNotice.value=b.message; await loadStudents(students.value?.current_page||1); }
  catch(e){error.value=(e as Error).message} finally{referralSaving.value=false}
}

async function loadEnrollmentSettings(){try{const r=await fetch('/api/admin/enrollment-settings',{credentials:'same-origin',headers:csrfHeaders()}),b=await r.json();if(b.settings)enrollmentSetting.value={enabled:!!b.settings.enabled,category_id:b.settings.category_id,lesson_number:b.settings.lesson_number};if(!categories.value.length)categories.value=b.categories||[]}catch(e){settingError.value=(e as Error).message}}
async function saveEnrollmentSettings(){settingError.value='';settingNotice.value='';const r=await fetch('/api/admin/enrollment-settings',{method:'PUT',credentials:'same-origin',headers:csrfHeaders(),body:JSON.stringify(enrollmentSetting.value)}),b=await r.json();if(!r.ok){settingError.value=b.message||'Settings could not be saved.';return}settingNotice.value='Enrollment form requirement saved.'}
function toggleAll(){selectedIds.value=allSelected.value?[]:currentStudents.value.map(s=>s.id)}
async function exportSelected(kind:'export'|'print'){if(!selectedIds.value.length)return;const r=await fetch(`/api/admin/students/enrollment/${kind}`,{method:'POST',credentials:'same-origin',headers:csrfHeaders(),body:JSON.stringify({student_ids:selectedIds.value})});if(!r.ok){const b=await r.json();error.value=b.message||'Export could not be generated.';return}if(kind==='export'){const blob=await r.blob(),a=document.createElement('a');a.href=URL.createObjectURL(blob);a.download='enrollment-forms.xlsx';a.click();setTimeout(() => URL.revokeObjectURL(a.href), 1000)}else{const html=await r.text(),w=window.open('','_blank');if(w){w.document.write(html);w.document.close()}}}
async function viewEnrollment(id:number){const r=await fetch(`/api/admin/students/${id}/enrollment`,{credentials:'same-origin',headers:csrfHeaders()}),b=await r.json();if(!r.ok){error.value=b.message||'Enrollment form could not be loaded.';return}reviewStudentId.value=id;reviewForms.value=b.forms;selectedRevision.value=null;studentRequirement.value=b.requirement?{enabled:!!b.requirement.enabled,category_id:b.requirement.category_id,lesson_number:b.requirement.lesson_number}:{...enrollmentSetting.value}}
async function saveStudentRequirement(){if(!reviewStudentId.value)return;const r=await fetch(`/api/admin/students/${reviewStudentId.value}/enrollment-settings`,{method:'PUT',credentials:'same-origin',headers:csrfHeaders(),body:JSON.stringify(studentRequirement.value)}),b=await r.json();if(!r.ok){error.value=b.message||'Student requirement could not be saved.';return}settingNotice.value='Student-specific enrollment requirement saved.'}
async function review(form:any,decision:'approve'|'revision'){if(!reviewStudentId.value)return;const r=await fetch(`/api/admin/students/${reviewStudentId.value}/enrollment/review`,{method:'POST',credentials:'same-origin',headers:csrfHeaders(),body:JSON.stringify({form_id:form.id,decision,reason:revisionReason.value})}),b=await r.json();if(!r.ok){error.value=b.message||'Review could not be saved.';return}form.status=b.form.status;revisionReason.value='';await loadStudents(students.value?.current_page||1)}

function scheduleSearch() {
  if (searchTimer) clearTimeout(searchTimer);
  searchTimer = setTimeout(() => void loadStudents(1), 250);
}
function resetStudentFilters() { search.value = ''; categoryId.value = ''; paceGroup.value = ''; batchId.value = ''; guideGroup.value = ''; guideRegion.value = ''; void loadStudents(1); }

async function viewStudent(id: number) {
  historyDeletionWarning.value = ''; permanentDeleteOpen.value = false; permanentDeletePhrase.value = '';
  detailLoading.value = true;
  detailError.value = '';
  passwordNotice.value = '';
  selectedStudent.value = null;
  try {
    const response = await fetch(`/api/admin/students/${id}`, { credentials: 'same-origin', headers: csrfHeaders() });
    const body = await response.json();
    if (!response.ok) throw new Error(body.message || 'Student details could not be loaded.');
    selectedStudent.value = body.student;
    selectedReferrerId.value = body.student.referrer ? String(body.student.referrer.id) : '';
    selectedCampaignId.value = body.student.referral_campaign ? String(body.student.referral_campaign.id) : '';
    profileDraft.value = {real_name:body.student.real_name,email:body.student.email,country:body.student.country||'',address:body.student.address||'',phone_country_code:body.student.phone_country_code||'',phone_number:body.student.phone_number||'',who_invited:body.student.who_invited||''};
    paceGroups.value = body.pace_groups;
  } catch (caught) {
    detailError.value = (caught as Error).message;
  } finally {
    detailLoading.value = false;
  }
}
async function assignStudentCampaign() {
  if (!selectedStudent.value || referralSaving.value) return;
  const target = referralCampaigns.value.find(item => String(item.id) === selectedCampaignId.value) || null;
  if (!window.confirm(`Assign ${target ? `promotional link “${target.name}”` : 'no promotional link'} to ${selectedStudent.value.real_name}? This does not change the guide or registration attribution history.`)) return;
  referralSaving.value = true; detailError.value = '';
  try {
    const response = await fetch(`/api/admin/students/${selectedStudent.value.id}/referral-campaign`, { method: 'PUT', credentials: 'same-origin', headers: csrfHeaders(), body: JSON.stringify({ campaign_id: selectedCampaignId.value ? Number(selectedCampaignId.value) : null }) });
    const body = await response.json();
    if (!response.ok) throw new Error(body.message || Object.values(body.errors || {}).flat()[0] as string || 'Promotional link could not be assigned.');
    selectedStudent.value = { ...selectedStudent.value, referral_campaign: body.student.referral_campaign };
    referralNotice.value = body.message; await loadStudents(students.value?.current_page || 1);
  } catch (caught) { detailError.value = (caught as Error).message; }
  finally { referralSaving.value = false; }
}
async function assignOneReferrer() {
  if (!selectedStudent.value) return;
  const target=selectedReferrerId.value ? referrers.value.find(item=>String(item.id)===selectedReferrerId.value) : null;
  if(!window.confirm(`Change ${selectedStudent.value.real_name}'s referrer to ${target ? `${target.name} (${target.role})` : 'Unassigned'}?`))return;
  referralSaving.value=true;detailError.value='';
  try{const r=await fetch(`/api/admin/students/${selectedStudent.value.id}/referrer`,{method:'PUT',credentials:'same-origin',headers:csrfHeaders(),body:JSON.stringify({referrer_id:selectedReferrerId.value?Number(selectedReferrerId.value):null})});const b=await r.json();if(!r.ok)throw new Error(b.message||Object.values(b.errors||{}).flat()[0] as string||'Referrer could not be updated.');selectedStudent.value={...selectedStudent.value,referrer:b.student.referrer};referralNotice.value=b.message;await loadStudents(students.value?.current_page||1)}catch(e){detailError.value=(e as Error).message}finally{referralSaving.value=false}
}

async function saveProfile() {
  if(!selectedStudent.value || savingProfile.value)return; savingProfile.value=true; detailError.value='';
  try { const r=await fetch(`/api/admin/students/${selectedStudent.value.id}`,{method:'PUT',credentials:'same-origin',headers:csrfHeaders(),body:JSON.stringify({name:profileDraft.value.real_name,...profileDraft.value})}); const b=await r.json(); if(!r.ok)throw new Error(b.message||'Student information could not be saved.'); selectedStudent.value={...selectedStudent.value,...b.student,personal_information:{...selectedStudent.value.personal_information,...b.student}}; editingProfile.value=false; await loadStudents(students.value?.current_page||1); }
  catch(e){detailError.value=(e as Error).message} finally{savingProfile.value=false}
}
async function setArchived(active:boolean) { if(!selectedStudent.value)return; const question=active?'Restore this student account?':'Archive this student and prevent sign-in while preserving history?'; if(!window.confirm(question))return; const r=await fetch(`/api/admin/students/${selectedStudent.value.id}/archive`,{method:'PATCH',credentials:'same-origin',headers:csrfHeaders(),body:JSON.stringify({is_active:active})}),b=await r.json(); if(!r.ok){detailError.value=b.message||'Account status could not be changed.';return} selectedStudent.value.is_active=b.is_active; await loadStudents(students.value?.current_page||1); }
async function deleteStudent() {
  if (!selectedStudent.value || !window.confirm('Delete this student account? If it has learning or Zoom history, you can archive it or choose permanent deletion.')) return;
  detailError.value = ''; historyDeletionWarning.value = '';
  try {
    const r = await fetch(`/api/admin/students/${selectedStudent.value.id}`, { method: 'DELETE', credentials: 'same-origin', headers: csrfHeaders() });
    const b = await r.json();
    if (!r.ok) {
      if (r.status === 422 && b.message === 'This student has learning or Zoom history. Archive the account to preserve its records.') {
        historyDeletionWarning.value = b.message; return;
      }
      throw new Error(b.message || 'Student account could not be deleted.');
    }
    studentDeleteNotice.value = b.message || 'Student account deleted.'; selectedStudent.value = null;
    await loadStudents(students.value?.current_page || 1);
  } catch (caught) { detailError.value = (caught as Error).message; }
}
function openPermanentDelete() { permanentDeletePhrase.value = ''; detailError.value = ''; permanentDeleteOpen.value = true; }
async function permanentlyDeleteStudent() {
  if (!selectedStudent.value || permanentDeleting.value || permanentDeletePhrase.value.trim() !== 'permanently delete') return;
  permanentDeleting.value = true; detailError.value = '';
  try {
    const r = await fetch(`/api/admin/students/${selectedStudent.value.id}/permanent`, { method: 'DELETE', credentials: 'same-origin', headers: csrfHeaders(), body: JSON.stringify({ confirmation_phrase: permanentDeletePhrase.value }) });
    const b = await r.json();
    if (!r.ok) throw new Error(b.message || Object.values(b.errors || {}).flat()[0] as string || 'Permanent deletion could not be completed.');
    studentDeleteNotice.value = b.message || 'Student account and associated records were permanently deleted.';
    permanentDeleteOpen.value = false; selectedStudent.value = null;
    await loadStudents(students.value?.current_page || 1);
  } catch (caught) { detailError.value = (caught as Error).message; }
  finally { permanentDeleting.value = false; }
}

async function updateStudentPassword(event: Event) {
  if (!selectedStudent.value || updatingPassword.value) return;
  const form = event.currentTarget as HTMLFormElement;
  const values = new FormData(form);
  const password = String(values.get('password') ?? '');
  const passwordConfirmation = String(values.get('password_confirmation') ?? '');
  if (!password || password !== passwordConfirmation) {
    detailError.value = 'The password confirmation does not match.';
    return;
  }
  if (!window.confirm('Update the password for ' + selectedStudent.value.real_name + '?')) return;
  updatingPassword.value = true; passwordNotice.value = ''; detailError.value = '';
  try {
    const response = await fetch('/api/admin/students/' + selectedStudent.value.id + '/password', {
      method: 'PUT', credentials: 'same-origin', headers: csrfHeaders(),
      body: JSON.stringify({ password, password_confirmation: passwordConfirmation }),
    });
    const body = await response.json();
    if (!response.ok) throw new Error(body.message || Object.values(body.errors || {}).flat()[0] as string || 'Student password could not be updated.');
    form.reset();
    passwordNotice.value = 'Student password updated.';
  } catch (caught) { detailError.value = (caught as Error).message; }
  finally { updatingPassword.value = false; }
}

async function resetStudentPassword() {
  if (!selectedStudent.value || resettingPassword.value) return;
  if (!window.confirm('Reset ' + selectedStudent.value.real_name + '\'s password to the configured default password?')) return;
  resettingPassword.value = true; passwordNotice.value = ''; detailError.value = '';
  try {
    const response = await fetch('/api/admin/students/' + selectedStudent.value.id + '/password/reset', {
      method: 'POST', credentials: 'same-origin', headers: csrfHeaders(),
    });
    const body = await response.json();
    if (!response.ok) throw new Error(body.message || Object.values(body.errors || {}).flat()[0] as string || 'Student password could not be reset.');
    document.querySelector<HTMLFormElement>('#student-password-form')?.reset();
    passwordNotice.value = 'Student password reset to the configured default.';
  } catch (caught) { detailError.value = (caught as Error).message; }
  finally { resettingPassword.value = false; }
}

async function saveTargets() {
  savingTargets.value = true; targetNotice.value = ''; targetError.value = '';
  try {
    const response = await fetch('/api/admin/pace-groups', { method: 'PUT', credentials: 'same-origin', headers: csrfHeaders(), body: JSON.stringify({ measurement_period: measurementPeriod.value, groups: paceGroups.value.map(group => ({ code: group.value, minimum_completed_lessons: targetDrafts.value[group.value] })) }) });
    const body = await response.json();
    if (!response.ok) throw new Error(body.message || Object.values(body.errors || {}).flat()[0] as string || 'Weekly targets could not be saved.');
    paceGroups.value = body.pace_groups;
    targetDrafts.value = Object.fromEntries(paceGroups.value.map(group => [group.value, group.minimum_completed_lessons]));
    measurementPeriod.value = paceGroups.value[0]?.measurement_period ?? measurementPeriod.value;
    targetNotice.value = 'Automatic grouping settings saved.';
  } catch (caught) { targetError.value = (caught as Error).message; }
  finally { savingTargets.value = false; }
}

function formatDate(value: string | null) {
  if (!value) return '—';
  return new Intl.DateTimeFormat(undefined, { dateStyle: 'medium' }).format(new Date(value));
}
function formatDateTime(value: string | null) {
  if (!value) return 'Schedule not set';
  return new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value));
}

onMounted(() => {void loadStudents();void loadEnrollmentSettings()});
</script>

<template>
  <div class="admin-students-page">
    <details class="pace-target-panel settings-collapse"><summary><span><b>ENROLLMENT FORM SETTINGS</b><strong>Lesson completion requirement</strong><small>Choose whether the form is locked until a student completes a lesson.</small></span><span class="collapse-action">Expand / collapse</span></summary><div class="settings-content"><p>Enable the requirement, choose a category, then set its published lesson number. Use 0 to make the form available immediately.</p><div class="enrollment-settings"><label class="setting-check"><input v-model="enrollmentSetting.enabled" type="checkbox"> Require lesson completion</label><label>Category<select v-model.number="enrollmentSetting.category_id"><option :value="null">Select category</option><option v-for="category in categories.filter(c=>!c.deleted_at)" :key="category.id" :value="category.id">{{ category.name }}</option></select></label><label>Lesson number<input v-model.number="enrollmentSetting.lesson_number" type="number" min="0" max="10000"></label><button class="primary" @click="saveEnrollmentSettings">Save requirement</button></div><p v-if="settingError" class="student-error" role="alert">{{ settingError }}</p><p v-if="settingNotice" class="student-success" role="status">{{ settingNotice }}</p></div></details>
    <details class="pace-target-panel settings-collapse"><summary><span><b>PACE SETTINGS</b><strong>Automatic A/B/C/D grouping</strong><small>Assign groups from completed lessons in the selected calendar period.</small></span><span class="collapse-action">Expand / collapse</span></summary><div class="settings-content"><label class="pace-period-setting">Measurement period<select v-model="measurementPeriod"><option value="weekly">Weekly · Monday through Sunday</option><option value="monthly">Monthly · calendar month</option></select></label><p>Enter the minimum number of completed lessons required for each group. Leave a target blank to disable that group. Targets must descend from A to D.</p><div class="pace-target-grid"><label v-for="group in paceGroups" :key="group.value">{{ group.label }}<span><input v-model.number="targetDrafts[group.value]" type="number" min="1" max="1000" :aria-label="`${group.label} minimum completed lessons`" placeholder="Not configured"><small>at least {{ targetDrafts[group.value] || '—' }} completed lessons / {{ measurementPeriod === 'monthly' ? 'month' : 'week' }}</small></span></label><button class="primary" :disabled="savingTargets" @click="saveTargets">{{ savingTargets ? 'Saving…' : 'Save grouping settings' }}</button></div><p v-if="targetError" class="student-error" role="alert">{{ targetError }}</p><p v-if="targetNotice" class="student-success" role="status">{{ targetNotice }}</p></div></details>
    <section class="student-list-panel">
      <div class="students-toolbar">
        <label class="student-search"><Search :size="17" /><input v-model="search" type="search" placeholder="Search name, email, or pseudocode" aria-label="Search students" @input="scheduleSearch"></label>
        <label class="student-filter">Category<select v-model="categoryId" @change="loadStudents(1)"><option value="">All categories</option><option v-for="category in categories" :key="category.id" :value="String(category.id)">{{ category.name }}{{ category.deleted_at ? ' (archived)' : category.is_active ? '' : ' (unavailable)' }}</option></select></label>
        <label class="student-filter">Pace group<select v-model="paceGroup" @change="loadStudents(1)"><option value="">All pace groups</option><option v-for="option in paceGroups" :key="option.value" :value="option.value">{{ option.label }}</option><option value="not_grouped">Not Yet Grouped</option></select></label>
        <label class="student-filter">Batch<select v-model="batchId" @change="loadStudents(1)"><option value="">All batches</option><option value="none">Unassigned</option><option v-for="batch in batches" :key="batch.id" :value="String(batch.id)">{{ batch.name }}{{ batch.deleted_at ? ' (Archived)' : '' }}</option></select></label>
        <label class="student-filter">Guide Group<select v-model="guideGroup" @change="loadStudents(1)"><option value="">All Groups</option><option value="unassigned">Unassigned</option><option v-for="group in guideGroups" :key="group" :value="group">{{ group }}</option></select></label>
        <label class="student-filter">Guide Region<select v-model="guideRegion" @change="loadStudents(1)"><option value="">All Regions</option><option value="unassigned">Unassigned</option><option v-for="region in guideRegions" :key="region" :value="region">{{ region }}</option></select></label>
        <button class="secondary-button" type="button" @click="resetStudentFilters">Clear filters</button>
      </div>
      <div class="bulk-toolbar"><label><input type="checkbox" :checked="allSelected" @change="toggleAll"> Select all on this page</label><span>{{ selectedIds.length }} selected</span><label v-if="selectedIds.length">Set referrer<select v-model="chosenReferrer"><option value="">Unassigned · remove referrer</option><option v-for="referrer in referrers" :key="referrer.id" :value="String(referrer.id)">{{ referrer.name }} · {{ referrer.role }}</option></select></label><button v-if="selectedIds.length" class="secondary-button" :disabled="referralSaving" @click="assignSelectedReferrer">{{ referralSaving?'Updating…':'Apply referrer' }}</button><button class="secondary-button" :disabled="!selectedIds.length" @click="exportSelected('export')">Export to Excel</button><button class="secondary-button" :disabled="!selectedIds.length" @click="exportSelected('print')">Print forms / Save PDF</button></div>
      <p v-if="referralNotice" class="student-success" role="status">{{ referralNotice }}</p>
      <p v-if="studentDeleteNotice" class="student-success" role="status">{{ studentDeleteNotice }}</p>
      <p v-if="error" class="student-error" role="alert">{{ error }}</p>
      <div class="student-table-wrap">
        <table class="student-table">
          <thead><tr><th scope="col">Select</th><th scope="col">Student</th><th scope="col">Pseudocode</th><th scope="col">Current category</th><th scope="col">Progress</th><th scope="col">Pace group</th><th scope="col">Guide / Referral source</th><th scope="col">Guide Group</th><th scope="col">Guide Region</th><th scope="col">Registered</th><th scope="col">Enrollment form</th><th scope="col">Status</th><th scope="col">Details</th></tr></thead>
          <tbody>
            <tr v-if="loading"><td colspan="13" class="student-table-message">Loading students…</td></tr>
            <tr v-else-if="!currentStudents.length"><td colspan="13" class="student-table-message">No students match these filters.</td></tr>
            <tr v-for="student in currentStudents" v-else :key="student.id">
              <td><input v-model="selectedIds" type="checkbox" :value="student.id" :aria-label="`Select ${student.name}`"></td>
              <td><strong>{{ student.name }}</strong><small>{{ student.email }}</small></td>
              <td><span class="student-pseudocode">{{ student.pseudocode }}</span></td>
              <td>{{ student.current_category?.name ?? 'Not started' }}<small v-if="student.current_category?.is_archived">Archived category</small><small v-else-if="student.current_category && !student.current_category.is_active">Unavailable category</small></td>
              <td><span>{{ student.progress.completed_lessons }} / {{ student.progress.total_lessons }} lessons</span><div class="student-progress-track"><span :style="{ width: `${student.progress.percentage}%` }"></span></div></td>
              <td>{{ paceLabel(student.pace_group) }}<small>{{ student.pace_completed_count }} completed {{ periodLabel(student.measurement_period) }}</small></td>
              <td>{{ student.referrer?.name || 'No guide assigned' }}<small v-if="student.referrer">Guide · {{ student.referrer.role }} · {{ student.referrer.email }}</small><small v-if="student.referral_campaign">Promotional link · {{ student.referral_campaign.name }}</small></td>
              <td>{{ student.referrer?.user_group || '—' }}</td><td>{{ student.referrer?.region || '—' }}</td>
              <td>{{ formatDate(student.registered_at) }}</td>
              <td><button class="student-view-button" @click="viewEnrollment(student.id)">{{ (student.enrollment_status||'not_started').replace('_',' ') }}</button><small>{{ formatDate(student.enrollment_submitted_at||null) }}</small></td>
              <td><span class="student-status" :class="student.is_active ? 'active' : 'inactive'">{{ student.is_active ? 'Active' : 'Inactive' }}</span></td>
              <td><button class="student-view-button" :aria-label="`View ${student.name}`" @click="viewStudent(student.id)"><Eye :size="16" /><span>View</span></button></td>
            </tr>
          </tbody>
        </table>
      </div>
      <div v-if="students" class="student-pagination"><span>{{ students.total }} students · {{ students.from || 0 }}–{{ students.to || 0 }} shown</span><label>Rows <select v-model.number="perPage" @change="loadStudents(1)"><option :value="25">25</option><option :value="50">50</option><option :value="100">100</option><option :value="500">500</option></select></label><div><button :disabled="students.current_page <= 1 || loading" aria-label="Previous page" @click="loadStudents(students.current_page - 1)"><ChevronLeft :size="17" /></button><span>Page {{ students.current_page }} of {{ students.last_page }}</span><button :disabled="students.current_page >= students.last_page || loading" aria-label="Next page" @click="loadStudents(students.current_page + 1)"><ChevronRight :size="17" /></button></div></div>
    </section>

    <section v-if="reviewStudentId" class="student-detail-panel"><div class="student-detail-heading"><div><p class="eyebrow">ENROLLMENT REVIEW</p><h2>Submission history</h2></div><button class="student-close-button" @click="reviewStudentId=null">Close</button></div><article class="student-info-card"><h3>Student-specific access requirement</h3><div class="enrollment-settings"><label class="setting-check"><input v-model="studentRequirement.enabled" type="checkbox"> Require lesson completion</label><label>Category<select v-model.number="studentRequirement.category_id"><option :value="null">Select category</option><option v-for="category in categories.filter(c=>!c.deleted_at)" :key="category.id" :value="category.id">{{ category.name }}</option></select></label><label>Lesson number (0 = immediate)<input v-model.number="studentRequirement.lesson_number" type="number" min="0"></label><button class="primary" @click="saveStudentRequirement">Save student setting</button></div><small>These values override the global enrollment settings.</small></article><article class="student-info-card revision-history-card"><h3>Revisions</h3><div class="revision-list" role="list"><button v-for="form in reviewForms" :key="form.id" class="revision-link" :class="{selected:selectedRevision===form.id}" @click="selectedRevision=form.id">Revision {{ form.revision }}</button></div></article><article v-if="reviewForms.find(f=>f.id===selectedRevision)" class="student-info-card resume-card"><template v-for="form in reviewForms.filter(f=>f.id===selectedRevision)" :key="form.id"><header class="resume-header"><div><p>STUDENT ADMISSION</p><h3>{{ [form.data.first_name,form.data.middle_name,form.data.last_name].filter(Boolean).join(' ') || 'Enrollment record' }}</h3><span>Revision {{ form.revision }} · {{ form.status }} · Submitted {{ formatDateTime(form.submitted_at) }}</span></div><img v-if="form.picture_path" :src="`/api/enrollment-forms/${form.id}/documents/picture`" alt="Student picture"></header><section class="resume-section"><h4>Personal Information</h4><div class="enrollment-admin-data"><div v-for="(value,key) in form.data" v-show="['first_name','middle_name','last_name','gender','birthday','age','civil_status','children','country_current','nationality','first_language','second_language','english_level','phone','email','facebook','address','province'].includes(String(key))" :key="key"><b>{{ String(key).replaceAll('_',' ') }}</b><span>{{ String(value) }}</span></div></div></section><section class="resume-section"><h4>Education and Ministry</h4><div class="enrollment-admin-data"><div v-for="(value,key) in form.data" v-show="!['first_name','middle_name','last_name','gender','birthday','age','civil_status','children','country_current','nationality','first_language','second_language','english_level','phone','email','facebook','address','province','privacy_acknowledged'].includes(String(key))" :key="key"><b>{{ String(key).replaceAll('_',' ') }}</b><span>{{ String(value) }}</span></div><div><b>Privacy acknowledgment</b><span>{{ form.privacy_acknowledged?'Acknowledged':'Not acknowledged' }} · {{ form.privacy_version||'—' }}</span></div></div></section><section class="resume-section resume-documents"><h4>Documents</h4><a v-if="form.id_document_path" :href="`/api/enrollment-forms/${form.id}/documents/id`" target="_blank" rel="noopener">View identification document</a><span v-else>No ID document uploaded</span><a v-if="form.picture_path" :href="`/api/enrollment-forms/${form.id}/documents/picture`" target="_blank" rel="noopener">View student picture</a><span v-else>No picture uploaded</span><img v-if="form.id_document_path && /\.(jpg|jpeg|png)$/i.test(form.id_document_path)" :src="`/api/enrollment-forms/${form.id}/documents/id`" alt="Student ID document"></section><p v-if="form.revision_reason" class="revision-return-note"><b>Revision instructions</b><br>{{ form.revision_reason }}</p><template v-if="form.status==='submitted'"><label class="revision-reason-field"><span>Revision instructions</span><small>Explain the specific information the student needs to update before resubmitting.</small><textarea v-model="revisionReason" rows="4" placeholder="Enter clear instructions for the student…"></textarea></label><div class="review-actions"><button class="primary" @click="review(form,'approve')">Approve submission</button><button class="secondary-button" @click="review(form,'revision')">Return for revision</button></div></template></template></article></section>

    <section v-if="detailLoading || detailError || selectedStudent" class="student-detail-panel" aria-labelledby="student-detail-title">
      <div class="student-detail-heading"><div><p class="eyebrow">STUDENT PROFILE</p><h2 id="student-detail-title">{{ selectedStudent?.real_name ?? 'Student details' }}</h2></div><button class="student-close-button" aria-label="Close student details" @click="selectedStudent = null; detailError = ''"><X :size="18" /></button></div>
      <p v-if="detailLoading" class="student-table-message">Loading student history…</p>
      <p v-if="detailError" class="student-error" role="alert">{{ detailError }}</p>
      <template v-if="selectedStudent">
        <div class="student-profile-actions"><button class="secondary-button" @click="editingProfile=!editingProfile">{{editingProfile?"Cancel edit":"Edit student information"}}</button><button class="secondary-button" @click="setArchived(!selectedStudent.is_active)">{{selectedStudent.is_active?"Archive account":"Restore account"}}</button><button class="category-action remove" @click="deleteStudent">Delete account</button></div><div v-if="historyDeletionWarning" class="permanent-delete-warning" role="alert"><strong>{{ historyDeletionWarning }}</strong><p>Archiving keeps the student’s records and prevents sign-in. Permanent deletion removes the account and its associated records.</p><button class="permanent-delete-button" type="button" @click="openPermanentDelete">Permanently Delete Account</button></div><form v-if="editingProfile" class="student-profile-edit" @submit.prevent="saveProfile"><label>Name<input v-model="profileDraft.real_name" maxlength="120" required></label><label>Email<input v-model="profileDraft.email" type="email" maxlength="255" required></label><label>Country<input v-model="profileDraft.country" maxlength="100"></label><label>Address<input v-model="profileDraft.address" maxlength="500"></label><label>Phone country code<input v-model="profileDraft.phone_country_code"></label><label>Phone number<input v-model="profileDraft.phone_number"></label><label>Who invited you?<input v-model="profileDraft.who_invited" maxlength="191"></label><button class="primary" :disabled="savingProfile">{{savingProfile?"Saving…":"Save student information"}}</button></form><div class="student-detail-grid">
          <article class="student-info-card"><h3><UserRound :size="17" /> Personal information</h3><dl><div><dt>Real name</dt><dd>{{ selectedStudent.personal_information.real_name }}</dd></div><div><dt>Email</dt><dd>{{ selectedStudent.personal_information.email }}</dd></div><div><dt>Country</dt><dd>{{ selectedStudent.personal_information.country || '—' }}</dd></div><div><dt>Complete address</dt><dd>{{ selectedStudent.personal_information.address || '—' }}</dd></div><div><dt>Phone</dt><dd>{{ selectedStudent.personal_information.phone_country_code || '' }} {{ selectedStudent.personal_information.phone_number || '—' }}</dd></div><div><dt>Pseudocode</dt><dd><span class="student-pseudocode">{{ selectedStudent.pseudocode }}</span><small>Permanent identifier · student editing is not available</small></dd></div><div><dt>Registration date</dt><dd>{{ formatDate(selectedStudent.registered_at) }}</dd><dt>Who invited you?</dt><dd>{{ selectedStudent.who_invited || "—" }}</dd></div><div><dt>Account status</dt><dd><span class="student-status" :class="selectedStudent.is_active ? 'active' : 'inactive'">{{ selectedStudent.is_active ? 'Active' : 'Inactive' }}</span></dd></div></dl></article>
          <article class="student-info-card"><h3>Referral assignments</h3><div class="referral-assignment-grid"><label><strong>Assign Guide</strong><small>Choose an active Member, Admin, or Super Admin account.</small><ReportSearchSelect v-model="selectedReferrerId" :options="referrers.map(item => ({value:String(item.id),label:`${item.name} · ${item.email} · ${item.role}`}))" placeholder="Search guide accounts"/><button class="secondary-button" :disabled="referralSaving" @click="assignOneReferrer">{{ referralSaving ? 'Updating…' : 'Save guide' }}</button></label><label><strong>Assign Promotional Link</strong><small>This current source is separate from the guide and registration history.</small><ReportSearchSelect v-model="selectedCampaignId" :options="campaignOptions" placeholder="Search promotional links"/><button class="secondary-button" :disabled="referralSaving" @click="assignStudentCampaign">{{ referralSaving ? 'Updating…' : 'Save promotional link' }}</button></label></div><p v-if="selectedStudent.referrer" class="muted">Current guide: {{ selectedStudent.referrer.name }} · {{ selectedStudent.referrer.email }}</p><p v-else class="muted">No guide is assigned.</p><p v-if="selectedStudent.referral_campaign" class="muted">Current promotional link: {{ selectedStudent.referral_campaign.name }} · {{ selectedStudent.referral_campaign.owner_email || selectedStudent.referral_campaign.owner_name || 'Owner unavailable' }}{{ selectedStudent.referral_campaign.is_active ? '' : ' · Inactive' }}</p><p v-else class="muted">No promotional link is assigned.</p></article>
          <article class="student-info-card"><h3><Clock3 :size="17" /> Learning assignment</h3><dl><div><dt>Current category</dt><dd>{{ selectedStudent.current_category?.name ?? 'Not started' }}<small v-if="selectedStudent.current_category">{{ selectedStudent.current_category.completed_lessons }} of {{ selectedStudent.current_category.total_lessons }} lessons · {{ selectedStudent.current_category.progress_percentage }}%</small></dd></div><div><dt>Automatic pace group</dt><dd><strong>{{ paceLabel(selectedStudent.pace_group) }}</strong><small>{{ selectedStudent.pace_completed_count }} completed {{ periodLabel(selectedStudent.measurement_period) }}</small></dd></div></dl></article>
        </div>
        <section class="student-info-card student-password-section" aria-labelledby="student-password-title">
          <h3 id="student-password-title">Password management</h3>
          <p class="student-password-help">Set a new password at the student’s request, or reset it to the configured default. Existing passwords are never shown.</p>
          <form id="student-password-form" class="student-password-form" @submit.prevent="updateStudentPassword">
            <label>New password<input name="password" type="password" autocomplete="new-password" minlength="8" required></label>
            <label>Confirm new password<input name="password_confirmation" type="password" autocomplete="new-password" minlength="8" required></label>
            <button class="primary" :disabled="updatingPassword || resettingPassword">{{ updatingPassword ? 'Updating…' : 'Update password' }}</button>
            <button type="button" class="secondary-button" :disabled="updatingPassword || resettingPassword" @click="resetStudentPassword">{{ resettingPassword ? 'Resetting…' : 'Reset to default' }}</button>
          </form>
          <p v-if="passwordNotice" class="student-success" role="status">{{ passwordNotice }}</p>
        </section>
        <section class="student-info-card student-zoom-section"><h3><Clock3 :size="17" /> Zoom assignment</h3><template v-if="selectedStudent.zoom_batch"><div class="student-zoom-list"><div><strong>{{ selectedStudent.zoom_batch.batch_name }}</strong><small>{{ selectedStudent.zoom_batch.topic || 'Meeting not created' }} · {{ formatDateTime(selectedStudent.zoom_batch.scheduled_at) }} · {{ selectedStudent.zoom_batch.recurrence?.frequency || 'one-time' }} · {{ selectedStudent.zoom_batch.registration_status }}</small><small v-if="selectedStudent.zoom_batch.registration_error">{{ selectedStudent.zoom_batch.registration_error }}</small></div><a v-if="selectedStudent.zoom_batch.join_url" :href="selectedStudent.zoom_batch.join_url" target="_blank" rel="noopener noreferrer">Individual join link <ExternalLink :size="14" /></a><a :href="`/admin/zoom?batch=${selectedStudent.zoom_batch.batch_id}`">Batch details</a></div></template><p v-else class="student-detail-empty">No Zoom batch is currently assigned to this student.</p></section>
        <section class="student-info-card student-history-section"><div class="student-detail-heading"><div><p class="eyebrow">LEARNING RECORD</p><h3>Detailed learning history</h3></div></div><div v-if="selectedStudent.learning_history.length" class="student-history-list"><article v-for="category in selectedStudent.learning_history" :key="category.id" class="student-history-category"><div class="student-history-heading"><div><strong>{{ category.name }}</strong><span v-if="category.is_archived" class="dashboard-archived">Archived</span></div><span>{{ category.completed_lessons }}/{{ category.total_lessons }} complete · {{ category.progress_percentage }}%</span></div><div class="student-progress-track"><span :style="{ width: `${category.progress_percentage}%` }"></span></div><p v-if="category.completed_at" class="student-history-complete">Category completed {{ formatDate(category.completed_at) }}</p><ul><li v-for="lesson in category.lessons" :key="lesson.id"><span class="history-state" :class="{ complete: lesson.is_completed }"><Check v-if="lesson.is_completed" :size="14" /><CirclePlay v-else :size="14" /></span><span>{{ lesson.title }}<small>{{ lesson.is_completed ? 'Completed' : lesson.last_watched_at ? 'In progress · '+lesson.progress_percentage+'%' : lesson.is_published ? 'Not started' : 'Archived' }}</small></span><time v-if="lesson.last_watched_at">{{ formatDate(lesson.last_watched_at) }}</time></li></ul></article></div><p v-else class="student-detail-empty">No learning history has been recorded yet.</p></section>
      </template>
    </section>
    <div v-if="permanentDeleteOpen" class="permanent-delete-backdrop" role="presentation" @click.self="permanentDeleteOpen=false">
      <section class="permanent-delete-modal" role="dialog" aria-modal="true" aria-labelledby="permanent-delete-title" aria-describedby="permanent-delete-warning">
        <h2 id="permanent-delete-title">Permanently Delete Student Account?</h2>
        <p id="permanent-delete-warning">This action is irreversible. All associated student data, including learning history, lesson progress, Zoom attendance, and other related records, will be permanently deleted. This action cannot be undone.</p>
        <label>Type <code>permanently delete</code> to continue<input v-model="permanentDeletePhrase" type="text" autocomplete="off" spellcheck="false" aria-label="Type permanently delete to confirm"></label>
        <p v-if="detailError" class="student-error" role="alert">{{ detailError }}</p>
        <div class="permanent-delete-actions"><button class="secondary-button" type="button" :disabled="permanentDeleting" @click="permanentDeleteOpen=false">Cancel</button><button class="permanent-delete-confirm" type="button" :disabled="permanentDeleting || permanentDeletePhrase.trim() !== 'permanently delete'" @click="permanentlyDeleteStudent">{{ permanentDeleting ? 'Deleting…' : 'Confirm Permanent Deletion' }}</button></div>
      </section>
    </div>
  </div>
</template>
