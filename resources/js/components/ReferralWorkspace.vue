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
    <header class="referral-intro"><p class="eyebrow">YOUR LEARNING JOURNEY</p><h2 id="referral-title">Pay It Forward</h2><p class="referral-subtitle">Share the opportunity to know God more deeply.</p><p>As you continue learning and deepening your understanding of God's Word, you can also help others discover this opportunity.</p><p>Share your personal Bible Study link or QR code with family, friends, or anyone who may be interested in knowing God more deeply.</p><p>A simple invitation can open the door for someone else to begin their own journey of understanding God's Word.</p></header>
    <p v-if="error" class="error" role="alert">{{ error }}</p>
    <div v-if="loading" class="empty" role="status">Loading your referral information…</div>
    <ReferralInviteCard v-else-if="referralUrl && shortReferralUrl" :referral-url="referralUrl" :short-referral-url="shortReferralUrl" account-label="Student" student-mode />
    <article class="referral-registrations"><header><div><p class="eyebrow">YOUR SHARED OPPORTUNITY</p><h3>The opportunity you've shared</h3><p>These are the people who registered for Bible Study through your personal link.</p></div></header>
      <p v-if="!loading && !registrations.length" class="empty"><strong>Your sharing journey starts here.</strong><span>Your personal link is ready whenever you'd like to share the opportunity with someone.</span></p>
      <div v-else-if="registrations.length" class="report-table-wrap"><table><thead><tr><th>Name</th><th>Registration date</th><th>Account status</th></tr></thead><tbody><tr v-for="(registration,index) in registrations" :key="`${registration.registered_at}-${index}`"><td>{{ registration.name }}</td><td>{{ formatDate(registration.registered_at) }}</td><td>{{ registration.status }}</td></tr></tbody></table></div>
    </article>
    <p class="referral-closing">By sharing what you've discovered, you can help someone else take their first step toward understanding God's Word.</p>
  </section>
</template>

<style scoped>
.referral-workspace{display:grid;gap:1.25rem}.referral-intro{max-width:78ch;padding:.25rem 0}.referral-intro h2{margin:.15rem 0;font-size:clamp(1.8rem,3vw,2.4rem);color:#244f3b}.referral-intro p{max-width:72ch;margin:.6rem 0;color:#536976;line-height:1.65}.referral-intro .referral-subtitle{margin:.2rem 0 .9rem;color:#356149;font-size:1.1rem;font-weight:600}.referral-registrations{padding:1.2rem;background:#fff;border:1px solid #dce7ed;border-radius:14px}.referral-registrations>header{display:flex;align-items:center;justify-content:space-between;gap:1rem;margin-bottom:.8rem}.referral-registrations>header p{max-width:65ch;margin:.4rem 0 0;color:#536976;line-height:1.5}.referral-registrations h3{margin:.15rem 0}.referral-registrations .empty{display:grid;gap:.3rem;padding:1rem;background:#f6fafb;border-radius:10px;color:#536976}.referral-registrations .empty strong{color:#254e3b}.referral-closing{max-width:72ch;margin:0;padding:.2rem .25rem;color:#65766d;font-size:.9rem;line-height:1.55}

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
