<script setup lang="ts">
import { onMounted, onUnmounted, ref, watch } from 'vue';

type AccessLogRow = {
  id: number; user_id: number | null; user_name: string | null; user_role: string | null;
  user_email: string | null; user_serial_no: string | null; attempted_identifier: string | null;
  event_type: string; ip_address: string | null; user_agent: string | null; occurred_at: string;
};
type Pagination = { current_page: number; last_page: number; per_page: number; total: number };

const rows = ref<AccessLogRow[]>([]);
const pagination = ref<Pagination>({ current_page: 1, last_page: 1, per_page: 25, total: 0 });
const search = ref(''), role = ref(''), event = ref(''), dateFrom = ref(''), dateTo = ref('');
const timezone = ref('UTC'), loading = ref(false), error = ref('');
let debounceTimer: ReturnType<typeof setTimeout> | undefined;
let requestSequence = 0;

async function load(page = 1) {
  const sequence = ++requestSequence;
  loading.value = true; error.value = '';
  try {
    const params = new URLSearchParams({ page: String(page), per_page: String(pagination.value.per_page) });
    if (search.value.trim()) params.set('search', search.value.trim());
    if (role.value) params.set('role', role.value);
    if (event.value) params.set('event', event.value);
    if (dateFrom.value) params.set('date_from', dateFrom.value);
    if (dateTo.value) params.set('date_to', dateTo.value);
    const response = await fetch(`/api/admin/access-logs?${params}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
    const body = await response.json();
    if (!response.ok) throw new Error(body.message || 'Access history could not be loaded.');
    if (sequence !== requestSequence) return;
    rows.value = body.data || [];
    pagination.value = body.pagination;
    timezone.value = body.timezone || 'UTC';
  } catch (caught) {
    if (sequence === requestSequence) error.value = (caught as Error).message;
  } finally {
    if (sequence === requestSequence) loading.value = false;
  }
}

function reset() {
  search.value = ''; role.value = ''; event.value = ''; dateFrom.value = ''; dateTo.value = '';
}
function dateLabel(value: string) {
  const normalized = value.includes('T') ? value : value.replace(' ', 'T') + 'Z';
  const date = new Date(normalized);
  return Number.isNaN(date.getTime()) ? value : new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short', timeZone: timezone.value }).format(date);
}
function browserLabel(agent: string | null) {
  if (!agent) return 'Unknown';
  const browser = agent.includes('Edg/') ? 'Edge' : agent.includes('Firefox/') ? 'Firefox' : agent.includes('Chrome/') ? 'Chrome' : agent.includes('Safari/') ? 'Safari' : 'Browser';
  const device = /Android/i.test(agent) ? 'Android' : /iPhone|iPad|iPod/i.test(agent) ? 'iOS' : /Windows/i.test(agent) ? 'Windows' : /Macintosh|Mac OS/i.test(agent) ? 'macOS' : /Linux/i.test(agent) ? 'Linux' : '';
  return device ? `${browser} · ${device}` : browser;
}
function eventLabel(value: string) {
  return ({ login: 'Login', logout: 'Logout', failed_login: 'Failed Login', session_expired: 'Session Expired' } as Record<string, string>)[value] || value;
}
function eventClass(value: string) {
  return value === 'login' ? 'access-event-login' : value === 'failed_login' ? 'access-event-failed' : 'access-event-neutral';
}

watch([search, role, event, dateFrom, dateTo], () => {
  if (debounceTimer) clearTimeout(debounceTimer);
  debounceTimer = setTimeout(() => void load(1), 250);
});
onMounted(() => void load());
onUnmounted(() => { if (debounceTimer) clearTimeout(debounceTimer); requestSequence++; });
</script>

<template>
  <section class="access-log-page" aria-labelledby="access-log-title">
    <div class="access-log-heading"><div><h2 id="access-log-title">User Access Log</h2><p>Account login and logout events, including unsuccessful sign-in attempts.</p></div><strong>{{ pagination.total.toLocaleString() }} matching records</strong></div>
    <div class="access-log-filters">
      <label class="access-log-search">Search by name, user ID, email, serial number, or attempted identifier<input v-model="search" type="search" maxlength="120" placeholder="Search access history"></label>
      <label>Role<select v-model="role"><option value="">All roles</option><option value="student">Student</option><option value="member">Member</option><option value="admin">Admin</option><option value="super_admin">Super Admin</option></select></label>
      <label>Activity<select v-model="event"><option value="">All activity</option><option value="login">Login</option><option value="logout">Logout</option><option value="failed_login">Failed Login</option><option value="session_expired">Session Expired</option></select></label>
      <label>From<input v-model="dateFrom" type="date"></label>
      <label>To<input v-model="dateTo" type="date"></label>
      <button class="access-log-reset" type="button" @click="reset">Reset filters</button>
    </div>
    <p v-if="error" class="access-log-error" role="alert">{{ error }} <button type="button" @click="load(pagination.current_page)">Try again</button></p>
    <div class="access-log-table-wrap">
      <table class="access-log-table"><thead><tr><th>User Name</th><th>User ID</th><th>Role</th><th>Activity</th><th>Date &amp; Time</th><th>IP Address</th><th>Browser / Device</th></tr></thead>
        <tbody><tr v-if="loading"><td colspan="7" class="access-log-empty">Loading access history…</td></tr>
          <tr v-else-if="!rows.length"><td colspan="7" class="access-log-empty">No access events match these filters.</td></tr>
          <template v-else><tr v-for="row in rows" :key="row.id">
            <td><strong>{{ row.user_name || 'Unverified sign-in attempt' }}</strong><small>{{ row.user_email || row.attempted_identifier || '—' }}</small></td>
            <td>{{ row.user_id ?? '—' }}</td><td>{{ row.user_role?.replace('_', ' ') || '—' }}</td>
            <td><span class="access-event-pill" :class="eventClass(row.event_type)">{{ eventLabel(row.event_type) }}</span></td>
            <td>{{ dateLabel(row.occurred_at) }}</td><td>{{ row.ip_address || '—' }}</td>
            <td :title="row.user_agent || ''">{{ browserLabel(row.user_agent) }}</td>
          </tr></template>
        </tbody>
      </table>
    </div>
    <div class="access-log-pagination"><span>Page {{ pagination.current_page }} of {{ pagination.last_page }}</span><div><button type="button" :disabled="loading || pagination.current_page <= 1" @click="load(pagination.current_page - 1)">Previous</button><button type="button" :disabled="loading || pagination.current_page >= pagination.last_page" @click="load(pagination.current_page + 1)">Next</button></div></div>
  </section>
</template>

<style scoped>
.access-log-page{display:grid;gap:1rem}.access-log-heading{display:flex;align-items:end;justify-content:space-between;gap:1rem}.access-log-heading h2{margin:0;font-size:1.25rem}.access-log-heading p{margin:.3rem 0 0;color:#64748b;font-size:.9rem}.access-log-heading>strong{color:#475569;font-size:.85rem;white-space:nowrap}.access-log-filters{display:grid;grid-template-columns:minmax(220px,2fr) repeat(4,minmax(120px,1fr)) auto;gap:.7rem;align-items:end;padding:1rem;border:1px solid #e2e8f0;border-radius:12px;background:white}.access-log-filters label{display:grid;gap:.35rem;color:#475569;font-size:.78rem;font-weight:600}.access-log-filters input,.access-log-filters select{min-width:0;height:38px;padding:.45rem .6rem;border:1px solid #cbd5e1;border-radius:7px;background:white;color:#17212b;font:inherit;font-size:.85rem}.access-log-search{grid-column:span 1}.access-log-reset,.access-log-pagination button{height:38px;padding:0 .85rem;border:1px solid #cbd5e1;border-radius:7px;background:#fff;color:#334155;font:inherit;font-size:.85rem;cursor:pointer}.access-log-reset:hover,.access-log-pagination button:not(:disabled):hover{background:#f1f5f9}.access-log-table-wrap{overflow:auto;border:1px solid #e2e8f0;border-radius:12px;background:#fff}.access-log-table{width:100%;border-collapse:collapse;font-size:.84rem}.access-log-table th,.access-log-table td{padding:.75rem .8rem;border-bottom:1px solid #edf2f7;text-align:left;white-space:nowrap}.access-log-table th{background:#f8fafc;color:#475569;font-size:.75rem;letter-spacing:.025em}.access-log-table td:first-child{white-space:normal;min-width:180px}.access-log-table td small{display:block;margin-top:.2rem;color:#64748b;font-size:.76rem}.access-log-empty{text-align:center!important;color:#64748b;padding:1.6rem!important}.access-event-pill{display:inline-flex;border-radius:999px;padding:.25rem .55rem;font-weight:600;font-size:.75rem}.access-event-login{background:#dcfce7;color:#166534}.access-event-failed{background:#fee2e2;color:#991b1b}.access-event-neutral{background:#e2e8f0;color:#334155}.access-log-pagination{display:flex;align-items:center;justify-content:space-between;color:#64748b;font-size:.85rem}.access-log-pagination div{display:flex;gap:.5rem}.access-log-pagination button:disabled{opacity:.45;cursor:not-allowed}.access-log-error{padding:.8rem 1rem;border-radius:8px;background:#fef2f2;color:#991b1b}.access-log-error button{margin-left:.5rem}@media(max-width:1050px){.access-log-filters{grid-template-columns:repeat(3,minmax(130px,1fr))}.access-log-search{grid-column:span 2}}@media(max-width:640px){.access-log-heading{align-items:start;flex-direction:column}.access-log-filters{grid-template-columns:1fr 1fr}.access-log-search{grid-column:span 2}.access-log-filters label:first-child{font-size:.73rem}.access-log-reset{grid-column:span 2}.access-log-table th,.access-log-table td{padding:.65rem .55rem}}
</style>
