<script setup lang="ts">
import { computed, ref } from 'vue';
import { Check, Copy, Download, ExternalLink } from '@lucide/vue';
import qrcode from 'qrcode-generator';

const props = defineProps<{ referralUrl: string; shortReferralUrl: string; serialNo?: string | null; accountLabel: string; studentMode?: boolean }>();
const copied = ref(false);
const message = ref('');
let copiedTimer: ReturnType<typeof setTimeout> | undefined;

const qrSvg = computed(() => {
  const code = qrcode(0, 'M');
  code.addData(props.shortReferralUrl, 'Byte');
  code.make();
  return code.createSvgTag({ cellSize: 6, margin: 4, scalable: true });
});
const qrImageUrl = computed(() => `data:image/svg+xml;charset=utf-8,${encodeURIComponent(qrSvg.value)}`);

async function copyLink(value: string, label: string) {
  try {
    await navigator.clipboard.writeText(value);
  } catch {
    const input = document.createElement('textarea');
    input.value = value;
    input.style.position = 'fixed';
    input.style.opacity = '0';
    document.body.append(input);
    input.select();
    const success = document.execCommand('copy');
    input.remove();
    if (!success) { message.value = 'Copying is unavailable in this browser. Select and copy the link above.'; return; }
  }
  message.value = `${label} copied.`;
  copied.value = true;
  if (copiedTimer) clearTimeout(copiedTimer);
  copiedTimer = setTimeout(() => copied.value = false, 1800);
}

async function downloadQr() {
  message.value = '';
  const blob = new Blob([qrSvg.value], { type: 'image/svg+xml;charset=utf-8' });
  const objectUrl = URL.createObjectURL(blob);
  const anchor = document.createElement('a');
  anchor.href = objectUrl;
  anchor.download = `${props.accountLabel.toLowerCase().replace(/[^a-z0-9]+/g, '-')}-registration-qr.svg`;
  document.body.append(anchor);
  anchor.click();
  anchor.remove();
  setTimeout(() => URL.revokeObjectURL(objectUrl), 1000);
}
</script>

<template>
  <section class="referral-invite-card" :class="{ 'student-invite': studentMode }" :aria-label="studentMode ? 'Share the opportunity' : `${accountLabel} registration invitation`">
    <div class="invite-copy">
      <template v-if="studentMode">
        <p class="eyebrow">YOUR INVITATION</p>
        <h2>Share the opportunity</h2>
        <h3>Your personal Bible Study link</h3>
        <p>This is your unique registration link. When someone registers through it, their registration will be connected to your invitation.</p>
      </template>
      <template v-else>
        <p class="eyebrow">YOUR INVITATION LINK</p>
        <h2>Invite someone to study</h2>
        <p v-if="accountLabel === 'Student'">Share this link or QR code with someone who wants to register for Bible Study. Their registration will be attributed to your invitation, and you can see them in your Referral tab.</p><p v-else>Share your personal link or let someone scan your QR code to register under your {{ accountLabel }} account.</p>
      </template>
      <code class="invite-url">{{ shortReferralUrl }}</code>
      <div class="invite-actions">
        <button class="primary" type="button" @click="copyLink(shortReferralUrl, 'Short link')"><Check v-if="copied" :size="16" /><Copy v-else :size="16" />{{ copied ? 'Copied' : studentMode ? 'Copy Link' : 'Copy Short Link' }}</button>
        <button class="secondary-button" type="button" @click="downloadQr"><Download :size="16" />Download QR code</button>
        <a class="invite-open-link" :href="shortReferralUrl" target="_blank" rel="noopener noreferrer">Open short link <ExternalLink :size="14" /></a>
      </div>
      <p v-if="studentMode" class="invite-share-tip">You can share it through Messenger, text messages, or other platforms.</p>
      <details class="invite-original"><summary>Show original registration link</summary><code class="invite-url">{{ referralUrl }}</code><button class="secondary-button" type="button" @click="copyLink(referralUrl, 'Original link')">Copy original link</button></details>
      <p v-if="serialNo" class="invite-serial"><span>{{ accountLabel }} serial</span><b>{{ serialNo }}</b></p>
      <p v-if="message" class="invite-message" role="status">{{ message }}</p>
    </div>
    <figure class="invite-qr">
      <template v-if="studentMode"><h3>Your personal QR code</h3><p>Others can scan this code to visit the Bible Study registration page. You can save it and share it whenever an opportunity comes.</p></template>
      <img :src="qrImageUrl" alt="QR code for your personal student registration link" loading="lazy">
      <figcaption v-if="!studentMode">Scan to open your registration link</figcaption>
    </figure>
  </section>
</template>

<style scoped>
.referral-invite-card{display:grid;grid-template-columns:minmax(0,1fr) 190px;align-items:center;gap:1.25rem;padding:1.4rem;background:#fff;border:1px solid #dce7ed;border-radius:16px;box-shadow:0 8px 26px #1232430b}
.referral-invite-card.student-invite{align-items:start;background:linear-gradient(135deg,#fff 0%,#fbfdfb 100%);border-color:#dce8df}.student-invite .invite-copy h2{margin:.15rem 0;color:#254e3b;font-size:1.2rem}.student-invite .invite-copy h3{margin:.3rem 0 .5rem;color:#153746;font-size:1.05rem}.student-invite .invite-qr{align-content:start;text-align:center}.student-invite .invite-qr h3{margin:.1rem 0;color:#254e3b;font-size:1rem}.student-invite .invite-qr p{margin:0;color:#536976;font-size:.82rem;line-height:1.5}.student-invite .invite-qr img{width:138px}.invite-share-tip{margin:.7rem 0 0;color:#536976;font-size:.88rem}
.invite-copy{min-width:0}.invite-copy h2{margin:.2rem 0 .45rem}.invite-copy>p:not(.eyebrow):not(.invite-serial):not(.invite-message){max-width:62ch;color:#536976}.invite-url{display:block;max-width:100%;overflow-wrap:anywhere;padding:.7rem .8rem;background:#f2f8fa;border:1px solid #e1edf1;border-radius:9px;color:#075c78;font-size:.9rem}.invite-original{display:grid;justify-items:start;gap:.5rem;margin-top:.75rem;color:#536976;font-size:.85rem}.invite-original summary{cursor:pointer}
.invite-actions{display:flex;align-items:center;gap:.6rem;flex-wrap:wrap;margin-top:.85rem}.invite-actions button{display:inline-flex;align-items:center;justify-content:center;gap:.4rem}.invite-open-link{display:inline-flex;align-items:center;gap:.3rem;padding:.5rem;color:#075c78;font-weight:650;text-decoration:none}.invite-serial{display:flex;gap:.5rem;align-items:baseline;margin:.9rem 0 0;color:#536976;font-size:.85rem}.invite-serial b{color:#153746}.invite-message{margin:.75rem 0 0;color:#805a13;font-size:.88rem}
.invite-qr{display:grid;justify-items:center;gap:.5rem;margin:0;padding:.75rem;background:#f7fafb;border:1px solid #e2edf1;border-radius:13px}.invite-qr img{display:block;width:148px;max-width:100%;aspect-ratio:1;object-fit:contain;background:#fff}.invite-qr figcaption{text-align:center;color:#536976;font-size:.76rem;line-height:1.35}
@media(max-width:650px){.referral-invite-card{grid-template-columns:minmax(0,1fr);padding:1rem}.invite-qr{grid-row:1;width:min(100%,210px);justify-self:center}.invite-actions>*{flex:1 1 140px}.invite-open-link{justify-content:center}}
</style>
