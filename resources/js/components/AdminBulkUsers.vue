<script setup lang="ts">
import { ref } from 'vue';

const props = defineProps<{ canImportAdmins: boolean }>();
const file = ref<File | null>(null), preview = ref<any>(null), loading = ref(false), message = ref(''), error = ref('');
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
  loading.value = true; error.value = ''; message.value = ''; preview.value = null;
  try {
    const form = new FormData(); form.append('file', file.value);
    preview.value = await request('/api/admin/users/bulk/preview', { method: 'POST', body: form });
  } catch (e) { error.value = (e as Error).message; }
  finally { loading.value = false; }
}
async function confirmImport() {
  if (!preview.value?.preview_token) return;
  loading.value = true; error.value = '';
  try {
    const result = await request('/api/admin/users/bulk/confirm', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ preview_token: preview.value.preview_token }) });
    message.value = `${result.created_count} account${result.created_count === 1 ? '' : 's'} imported. Temporary passwords were assigned from server configuration; each account must change its password at first sign in.`;
    preview.value = null; file.value = null;
  } catch (e) { error.value = (e as Error).message; }
  finally { loading.value = false; }
}
</script>

<template>
  <section class="bulk-users-workspace" aria-labelledby="bulk-users-title">
    <header class="page-heading"><div><p class="eyebrow">ACCOUNT MANAGEMENT</p><h2 id="bulk-users-title">Bulk user upload</h2><p class="muted">Import accounts securely with a review step before anything is created.</p></div></header>
    <div class="bulk-users-grid">
      <article class="panel"><p class="eyebrow">01 · PREPARE</p><h3>Start with a template</h3><p>Required columns are name, email, and role. Admin and Member serial numbers can be left blank to generate them.</p><div class="action-row"><button class="secondary" type="button" @click="download('csv')">Download CSV template</button><button class="secondary" type="button" @click="download('xlsx')">Download Excel template</button></div><p class="muted">Student and Super Admin rows must leave serial number blank. A referring Member serial is optional for students.</p></article>
      <article class="panel"><p class="eyebrow">02 · REVIEW</p><h3>Upload and preview</h3><label class="file-drop">Choose a CSV or .xlsx file<input type="file" accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" @change="file = ($event.target as HTMLInputElement).files?.[0] || null" /></label><p v-if="file" class="muted">{{ file.name }} · {{ Math.ceil(file.size / 1024) }} KB</p><p v-if="!props.canImportAdmins" class="muted">Admin and Super Admin imports are restricted to Super Admin accounts.</p><button class="primary" type="button" :disabled="!file || loading" @click="inspect">{{ loading ? 'Checking file…' : 'Validate and preview' }}</button></article>
    </div>
    <p v-if="error" class="error" role="alert">{{ error }}</p><p v-if="message" class="success" role="status">{{ message }}</p>
    <article v-if="preview" class="panel preview-panel"><div class="preview-heading"><div><p class="eyebrow">03 · CONFIRM</p><h3>Import preview</h3></div><div class="preview-counts"><strong>{{ preview.valid_count }} ready</strong><span>{{ preview.error_count }} rows with errors</span></div></div>
      <p class="muted">Passwords are not included in the preview. A configured temporary password will be assigned and must be changed at first sign in.</p>
      <div v-if="preview.rows?.length" class="table-scroll"><table><thead><tr><th>Row</th><th>Name</th><th>Email</th><th>Role</th><th>Serial number</th></tr></thead><tbody><tr v-for="row in preview.rows" :key="row.row"><td>{{ row.row }}</td><td>{{ row.name }}</td><td>{{ row.email }}</td><td>{{ row.role }}</td><td>{{ row.serial_no || 'Generated on import' }}</td></tr></tbody></table></div>
      <div v-if="preview.errors?.length" class="row-errors"><h4>Rows to fix</h4><ul><li v-for="row in preview.errors" :key="row.row"><b>Row {{ row.row }}<span v-if="row.email"> · {{ row.email }}</span></b><ul><li v-for="text in row.messages" :key="text">{{ text }}</li></ul></li></ul></div>
      <footer class="action-row"><button class="primary" type="button" :disabled="loading || !preview.preview_token || preview.error_count" @click="confirmImport">{{ loading ? 'Importing…' : `Import ${preview.valid_count} accounts` }}</button><small v-if="preview.expires_in_minutes">Preview expires in {{ preview.expires_in_minutes }} minutes.</small></footer>
    </article>
  </section>
</template>

<style scoped>
.bulk-users-workspace{display:grid;gap:1rem}.bulk-users-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:1rem}.panel{background:white;border:1px solid #dce7ed;border-radius:16px;padding:1.25rem;box-shadow:0 8px 26px #1232430b}.panel h3{margin:.25rem 0 .6rem}.panel p{line-height:1.55}.file-drop{display:grid;gap:.7rem;padding:1rem;border:1px dashed #8bb6c7;border-radius:12px;background:#f5fbfd;font-weight:600}.action-row{display:flex;gap:.65rem;align-items:center;flex-wrap:wrap;margin-top:1rem}.preview-heading{display:flex;justify-content:space-between;gap:1rem;align-items:center}.preview-counts{display:grid;text-align:right;gap:.25rem}.table-scroll{overflow:auto;margin:1rem 0}.table-scroll table{width:100%;border-collapse:collapse}.table-scroll th,.table-scroll td{text-align:left;padding:.7rem;border-bottom:1px solid #e5edf1;white-space:nowrap}.row-errors{background:#fff8f6;border:1px solid #f2d1c9;border-radius:12px;padding:1rem}.row-errors ul{padding-left:1.25rem}.row-errors>ul>li{margin:.55rem 0}.muted{color:#536976}@media(max-width:760px){.bulk-users-grid{grid-template-columns:1fr}.preview-heading{align-items:flex-start;flex-direction:column}.preview-counts{text-align:left}}
</style>
