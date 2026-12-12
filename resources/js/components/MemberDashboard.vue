<script setup lang="ts">
import { onMounted, ref } from 'vue';
import ReferralInviteCard from './ReferralInviteCard.vue';
const data = ref<any>(null), loading = ref(true), error = ref('');
onMounted(async () => { const controller = new AbortController(); const timeout = setTimeout(() => controller.abort(), 25000); try { const r = await fetch('/api/member/dashboard', { credentials: 'same-origin', signal: controller.signal, headers: { Accept: 'application/json' } }); const body = await r.json(); if (!r.ok) throw new Error(body.message || 'Member dashboard could not be loaded.'); data.value = body; } catch (e) { error.value = (e as Error).name === 'AbortError' ? 'Member dashboard took too long to load. Refresh to try again.' : (e as Error).message; } finally { clearTimeout(timeout); loading.value = false; } });
</script>
<template>
  <section class="member-dashboard">
    <p v-if="loading" class="muted" role="status">Loading your workspace…</p><p v-else-if="error" class="error" role="alert">{{ error }}</p>
    <template v-else-if="data">
      <ReferralInviteCard :referral-url="data.member.referral_url" :short-referral-url="data.member.short_url" :serial-no="data.member.serial_no" account-label="Member" />
      <section class="member-stats"><article><span>Invited students</span><b>{{ data.summary.invited_students }}</b></article><article><span>Active in last 30 days</span><b>{{ data.summary.active_students_30_days }}</b></article><article><span>Lessons completed</span><b>{{ data.summary.completed_lessons }}</b></article></section>
      <section class="member-students"><header><div><p class="eyebrow">YOUR COMMUNITY</p><h2>Invited students</h2></div><span>{{ data.students.length }} shown</span></header><p v-if="!data.students.length" class="empty">Students who register through your invitation link will appear here.</p><div v-else class="member-table-wrap"><table><thead><tr><th>Student</th><th>Registered</th><th>Completed lessons</th><th>Last activity</th></tr></thead><tbody><tr v-for="student in data.students" :key="student.id"><td>{{ student.name }}</td><td>{{ new Date(student.registered_at).toLocaleDateString() }}</td><td>{{ student.completed_lessons }}</td><td>{{ student.last_activity ? new Date(student.last_activity).toLocaleDateString() : 'No activity yet' }}</td></tr></tbody></table></div></section>
    </template>
  </section>
</template>
<style scoped>
.member-dashboard{display:grid;gap:1rem}.member-students,.member-stats article{background:#fff;border:1px solid #dce7ed;border-radius:16px;box-shadow:0 8px 26px #1232430b}.member-stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:1rem}.member-stats article{padding:1.2rem;display:grid;gap:.4rem}.member-stats article span,.member-students header>span{color:#536976}.member-stats b{font-size:1.8rem;color:#075c78}.member-students{padding:1.2rem}.member-students header{display:flex;justify-content:space-between;align-items:center}.member-table-wrap{overflow:auto}.member-table-wrap table{border-collapse:collapse;width:100%}.member-table-wrap th,.member-table-wrap td{padding:.75rem;text-align:left;border-bottom:1px solid #e5edf1;white-space:nowrap}.member-table-wrap th{color:#536976;font-size:.82rem}.empty{padding:1rem;background:#f7fafb;border-radius:10px}@media(max-width:700px){.member-stats{grid-template-columns:1fr}}
</style>
