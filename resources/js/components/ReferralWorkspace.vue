<script setup lang="ts">
import { onMounted, ref } from 'vue';
import ReferralInviteCard from './ReferralInviteCard.vue';

type Registration = { name: string; registered_at: string; status: string };
const referralUrl = ref(''), shortReferralUrl = ref(''), registrations = ref<Registration[]>([]), loading = ref(true), error = ref('');

onMounted(async () => {
  try {
    const response = await fetch('/api/referrals/mine', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
    const body = await response.json();
    if (!response.ok) throw new Error(body.message || 'Your referral information could not be loaded.');
    referralUrl.value = body.referral_url;
    shortReferralUrl.value = body.short_url;
    registrations.value = body.registrations || [];
  } catch (caught) { error.value = (caught as Error).message; }
  finally { loading.value = false; }
});

function formatDate(value: string) { return new Intl.DateTimeFormat(undefined, { dateStyle: 'medium' }).format(new Date(value)); }
</script>

<template>
  <section class="referral-workspace" aria-labelledby="referral-title">
    <header><p class="eyebrow">INVITE SOMEONE TO STUDY</p><h2 id="referral-title">Share your Bible Study link</h2><p>Send your personal link or QR code to someone who wants to register for Bible Study. When they register through your link, their account is connected to your invitation, and they will appear below.</p></header>
    <p v-if="error" class="error" role="alert">{{ error }}</p>
    <div v-if="loading" class="empty" role="status">Loading your referral information…</div>
    <ReferralInviteCard v-else-if="referralUrl && shortReferralUrl" :referral-url="referralUrl" :short-referral-url="shortReferralUrl" account-label="Student" />
    <article class="referral-registrations"><header><div><p class="eyebrow">YOUR INVITATIONS</p><h3>People who registered through your link</h3></div><span>{{ registrations.length }} shown</span></header>
      <p v-if="!loading && !registrations.length" class="empty">No one has registered through your link yet. Share it with someone who would like to study.</p>
      <div v-else-if="registrations.length" class="report-table-wrap"><table><thead><tr><th>Name</th><th>Registration date</th><th>Account status</th></tr></thead><tbody><tr v-for="(registration,index) in registrations" :key="`${registration.registered_at}-${index}`"><td>{{ registration.name }}</td><td>{{ formatDate(registration.registered_at) }}</td><td>{{ registration.status }}</td></tr></tbody></table></div>
    </article>
  </section>
</template>

<style scoped>
.referral-workspace{display:grid;gap:1rem}.referral-workspace>header p:last-child{max-width:72ch;color:#536976;line-height:1.55}.referral-workspace>header h2{margin:.2rem 0 .45rem}.referral-registrations{padding:1rem;background:#fff;border:1px solid #dce7ed;border-radius:14px}.referral-registrations>header{display:flex;align-items:center;justify-content:space-between;gap:1rem;margin-bottom:.8rem}.referral-registrations h3{margin:.15rem 0}.referral-registrations>header>span{color:#536976;font-size:.88rem}.empty{padding:1rem;background:#f6fafb;border-radius:10px;color:#536976}

/* ========================================
   RESPONSIVE REPORT TABLE
   No HTML changes required
======================================== */

.report-table-wrap {
  width: 100%;
  overflow-x: auto;
  border: 1px solid #e5e7eb;
  border-radius: 12px;
  background: #ffffff;
}

.report-table-wrap table {
  width: 100%;
  border-collapse: collapse;
  text-align: left;
  font-size: 14px;
  color: #374151;
}

.report-table-wrap thead {
  background: #f8fafc;
}

.report-table-wrap th {
  padding: 14px 18px;
  color: #64748b;
  font-size: 12px;
  font-weight: 600;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  white-space: nowrap;
  border-bottom: 1px solid #e5e7eb;
}

.report-table-wrap td {
  padding: 16px 18px;
  border-bottom: 1px solid #f1f5f9;
  vertical-align: middle;
}

.report-table-wrap tbody tr:last-child td {
  border-bottom: none;
}

.report-table-wrap tbody tr:hover {
  background: #f8fafc;
}

/* ========================================
   TABLET
======================================== */

@media (max-width: 768px) {
  .report-table-wrap th,
  .report-table-wrap td {
    padding: 12px 14px;
  }
}

/* ========================================
   MOBILE
======================================== */

@media (max-width: 600px) {
  .report-table-wrap {
    overflow: visible;
    border: none;
    background: transparent;
  }

  .report-table-wrap table,
  .report-table-wrap tbody {
    display: block;
    width: 100%;
  }

  .report-table-wrap thead {
    display: none;
  }

  .report-table-wrap tbody {
    display: grid;
    gap: 12px;
  }

  .report-table-wrap tbody tr {
    display: grid;
    grid-template-columns: 1fr;
    padding: 4px 16px;
    border: 1px solid #e5e7eb;
    border-radius: 12px;
    background: #ffffff;
    box-shadow: 0 1px 3px rgba(0, 0, 0, 0.04);
  }

  .report-table-wrap tbody tr:hover {
    background: #ffffff;
  }

  .report-table-wrap td {
    display: block;
    padding: 12px 0;
    border-bottom: 1px solid #f1f5f9;
    font-size: 13px;
    overflow-wrap: anywhere;
  }

  .report-table-wrap td:last-child {
    border-bottom: none;
  }

  /* First column stands out as the record title */
  .report-table-wrap td:first-child {
    font-weight: 600;
    color: #111827;
  }

  /* Labels generated automatically from the existing table header */
  .report-table-wrap tbody td::before {
    display: block;
    margin-bottom: 5px;
    color: #64748b;
    font-size: 11px;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.04em;
  }

  .report-table-wrap tbody td:nth-child(1)::before {
    content: "Name";
  }

  .report-table-wrap tbody td:nth-child(2)::before {
    content: "Registration date";
  }

  .report-table-wrap tbody td:nth-child(3)::before {
    content: "Account status";
  }
}

</style>
