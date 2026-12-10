<script setup lang="ts">
import { ref } from 'vue';

const props = defineProps<{ canImportAdmins: boolean }>();
type PreviewRow = { row:number; name:string; email:string; role:string; serial_no:string|null; group:string|null; region:string|null; serial_will_be_generated:boolean; status:'ready'|'attention'|'invalid'; messages:string[]; matched_account?:{name:string;email:string;role:string;serial_no:string|null}|null; can_update:boolean; decision:'update_existing'|'skip'|null; update_summary?:{name:{from:string;to:string};group?:{from:string|null;to:string}|null;region?:{from:string|null;to:string}|null}|null };
type Preview = { preview_token:string; total_rows:number; ready_count:number; attention_count:number; invalid_count:number; rows:PreviewRow[]; expires_in_minutes:number };
const file = ref<File | null>(null), preview = ref<Preview | null>(null), result = ref<any>(null), loading = ref(false), message = ref(''), error = ref('');
async function request(url: string, init: RequestInit = {}) {
  const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content || '';
  const response = await fetch(url, { credentials: 'same-origin', ...init, headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf, ...init.headers } });
  const body = await response.json().catch(() => ({}));
  if (!response.ok) throw new Error(body.message || Object.values(body.errors || {}).flat()[0] as string || 'The request could not be completed.');
  return body;
}
async function download(format: 'csv' | 'xlsx') {
  error.value = '';
  try {
    const response = await fetch(`/api/admin/users/bulk/template?format=${format}`, { credentials: 'same-origin' });
    if (!response.ok) throw new Error('Could not download the template.');
    const url = URL.createObjectURL(await response.blob()), anchor = document.createElement('a');
    anchor.href = url; anchor.download = `bulk-users-template.${format}`; anchor.click(); setTimeout(() => URL.revokeObjectURL(url), 1000);
  } catch (e) { error.value = (e as Error).message; }
}
async function inspect() {
  if (!file.value) return;
  loading.value = true; error.value = ''; message.value = ''; preview.value = null; result.value = null;
  try {
    const form = new FormData(); form.append('file', file.value);
    preview.value = await request('/api/admin/users/bulk/preview', { method: 'POST', body: form });
  } catch (e) { error.value = (e as Error).message; }
  finally { loading.value = false; }
}
async function resolveRow(row: PreviewRow, action: 'update_existing'|'skip') {
  if (!preview.value || loading.value) return;
  if (action === 'update_existing' && row.update_summary && !window.confirm(`Update the existing account with the supplied name, Group, and Region values? Email, serial number, role, password, learner identity, learning history, and referral history will stay unchanged.`)) return;
  loading.value = true; error.value = '';
  try {
    const body = await request('/api/admin/users/bulk/resolve', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ preview_token: preview.value.preview_token, row: row.row, action }) });
    const index = preview.value.rows.findIndex(item => item.row === row.row);
    if (index >= 0) preview.value.rows[index] = body.row;
    preview.value = { ...preview.value, ready_count: body.ready_count, attention_count: body.attention_count, invalid_count: body.invalid_count };
    message.value = body.message;
  } catch (caught) { error.value = (caught as Error).message; }
  finally { loading.value = false; }
}
async function confirmImport() {
  if (!preview.value?.preview_token) return;
  loading.value = true; error.value = '';
  try {
    const summary = await request('/api/admin/users/bulk/confirm', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ preview_token: preview.value.preview_token }) });
    result.value = summary;
    message.value = `${summary.imported_count} imported · ${summary.updated_count} updated · ${summary.skipped_count} skipped · ${summary.attention_count} need attention · ${summary.failed_count} failed.`;
    file.value = null;
  } catch (e) { error.value = (e as Error).message; }
  finally { loading.value = false; }
}
function downloadResults() { if (preview.value?.preview_token) window.location.href = `/api/admin/users/bulk/results/${preview.value.preview_token}`; }
function statusLabel(row:PreviewRow) { if (row.decision === 'skip') return 'Will skip'; if (row.decision === 'update_existing') return 'Will update'; return row.status === 'ready' ? 'Ready to import' : row.status === 'attention' ? 'Requires attention' : 'Invalid'; }
const readyToProcess = () => (preview.value?.ready_count || 0) + (preview.value?.rows.filter(row => row.decision === 'update_existing' || row.decision === 'skip').length || 0);
</script>

<template>
  <section class="bulk-users-workspace" aria-labelledby="bulk-users-title">
    <header class="page-heading"><div><p class="eyebrow">ACCOUNT MANAGEMENT</p><h2 id="bulk-users-title">Bulk user upload</h2><p class="muted">Import accounts securely with a review step before anything is created.</p></div></header>
    <div class="bulk-users-grid">
      <article class="panel"><p class="eyebrow">01 · PREPARE</p><h3>Start with a template</h3><p>Required columns are name, email, and role. Admin and Member serial numbers can be left blank to generate them.</p><div class="action-row"><button class="secondary" type="button" @click="download('csv')">Download CSV template</button><button class="secondary" type="button" @click="download('xlsx')">Download Excel template</button></div><p class="muted">Student and Super Admin rows must leave serial number blank. A referring Member serial is optional for students.</p></article>
      <article class="panel"><p class="eyebrow">02 · REVIEW</p><h3>Upload and preview</h3><label class="file-drop">Choose a CSV or .xlsx file<input type="file" accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" @change="file = ($event.target as HTMLInputElement).files?.[0] || null" /></label><p v-if="file" class="muted">{{ file.name }} · {{ Math.ceil(file.size / 1024) }} KB</p><p v-if="!props.canImportAdmins" class="muted">Admin and Super Admin imports are restricted to Super Admin accounts.</p><button class="primary" type="button" :disabled="!file || loading" @click="inspect">{{ loading ? 'Checking file…' : 'Validate and preview' }}</button></article>
    </div>
    <p v-if="error" class="error" role="alert">{{ error }}</p><p v-if="message" class="success" role="status">{{ message }}</p>
    <article v-if="preview" class="panel preview-panel"><div class="preview-heading"><div><p class="eyebrow">03 · REVIEW</p><h3>Import preview</h3></div><div class="preview-counts"><strong>{{ preview.total_rows }} total rows</strong><span>{{ preview.ready_count }} ready · {{ preview.attention_count }} need attention · {{ preview.invalid_count }} invalid</span></div></div>
      <p class="muted">Ready rows can be imported while other rows remain unresolved. Group and Region apply only to Member, Admin, and Super Admin rows. Duplicate updates apply supplied profile values; email, serial number, role, password, learner identity, progress, and referral history stay unchanged.</p>
      <div v-if="preview.rows?.length" class="table-scroll"><table><thead><tr><th>Row</th><th>Account details</th><th>Current match / reason</th><th>Review</th></tr></thead><tbody><tr v-for="row in preview.rows" :key="row.row" :class="`import-row-${row.status}`"><td>{{ row.row }}</td><td><b>{{ row.name || 'Name missing' }}</b><small>{{ row.email || 'Email missing' }} · {{ row.role || 'Role missing' }}</small><small>Serial: {{ row.serial_no || (row.serial_will_be_generated ? 'Generated on import' : '—') }}</small><small v-if="row.role !== 'student'">Group: {{ row.group || '—' }} · Region: {{ row.region || '—' }}</small></td><td><template v-if="row.matched_account"><b>{{ row.matched_account.name }}</b><small>{{ row.matched_account.email }} · {{ row.matched_account.role }} · {{ row.matched_account.serial_no || 'No serial' }}</small></template><ul v-if="row.messages?.length"><li v-for="text in row.messages" :key="text">{{ text }}</li></ul></td><td><strong>{{ statusLabel(row) }}</strong><div v-if="row.status !== 'ready' && !result" class="row-actions"><button v-if="row.status === 'attention' && row.can_update && row.decision !== 'update_existing'" class="secondary-button" :disabled="loading" @click="resolveRow(row,'update_existing')">Update existing account</button><button v-if="!row.decision" class="secondary-button" :disabled="loading" @click="resolveRow(row,'skip')">Skip row</button></div></td></tr></tbody></table></div>
      <footer v-if="!result" class="action-row"><button class="primary" type="button" :disabled="loading || !preview.preview_token || !readyToProcess()" @click="confirmImport">{{ loading ? 'Processing rows…' : `Import ${preview.ready_count} and apply selected updates` }}</button><small v-if="preview.expires_in_minutes">Preview expires in {{ preview.expires_in_minutes }} minutes.</small></footer>
      <section v-if="result" class="import-results"><h4>Import results</h4><p>{{ message }}</p><button class="secondary-button" type="button" @click="downloadResults">Download row results CSV</button><div class="table-scroll"><table><thead><tr><th>Row</th><th>Name</th><th>Email</th><th>Result</th><th>Details</th></tr></thead><tbody><tr v-for="row in result.results" :key="row.row"><td>{{ row.row }}</td><td>{{ row.name }}</td><td>{{ row.email }}</td><td>{{ row.status }}</td><td>{{ row.message }}</td></tr></tbody></table></div></section>
    </article>
  </section>
</template>

<style scoped>
.bulk-users-workspace{display:grid;gap:1rem}.bulk-users-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:1rem}.panel{background:white;border:1px solid #dce7ed;border-radius:16px;padding:1.25rem;box-shadow:0 8px 26px #1232430b}.panel h3{margin:.25rem 0 .6rem}.panel p{line-height:1.55}.file-drop{display:grid;gap:.7rem;padding:1rem;border:1px dashed #8bb6c7;border-radius:12px;background:#f5fbfd;font-weight:600}.action-row{display:flex;gap:.65rem;align-items:center;flex-wrap:wrap;margin-top:1rem}.preview-heading{display:flex;justify-content:space-between;gap:1rem;align-items:center}.preview-counts{display:grid;text-align:right;gap:.25rem}.table-scroll{overflow:auto;margin:1rem 0}.table-scroll table{width:100%;border-collapse:collapse}.table-scroll th,.table-scroll td{text-align:left;padding:.7rem;border-bottom:1px solid #e5edf1;white-space:nowrap}.row-errors{background:#fff8f6;border:1px solid #f2d1c9;border-radius:12px;padding:1rem}.row-errors ul{padding-left:1.25rem}.row-errors>ul>li{margin:.55rem 0}.muted{color:#536976}@media(max-width:760px){.bulk-users-grid{grid-template-columns:1fr}.preview-heading{align-items:flex-start;flex-direction:column}.preview-counts{text-align:left}}
</style>
