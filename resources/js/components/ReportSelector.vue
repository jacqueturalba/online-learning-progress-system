<script setup lang="ts">
import { computed } from 'vue';

export type ReportNavigationOption = {
  key: string;
  title: string;
  description: string;
  group: string;
};

const props = defineProps<{
  modelValue: string;
  options: ReportNavigationOption[];
}>();
const emit = defineEmits<{ 'update:modelValue': [value: string] }>();

const selected = computed(() => props.options.find(option => option.key === props.modelValue));
const groups = computed(() => [...new Set(props.options.map(option => option.group))]);
</script>

<template>
  <section class="report-selector" aria-label="Choose a report">
    <label class="report-selector-field">
      <span class="report-selector-label">Report</span>
      <select :value="modelValue" @change="emit('update:modelValue', ($event.target as HTMLSelectElement).value)">
        <optgroup v-for="group in groups" :key="group" :label="group">
          <option v-for="option in options.filter(item => item.group === group)" :key="option.key" :value="option.key">
            {{ option.title }}
          </option>
        </optgroup>
      </select>
    </label>
    <div v-if="selected" class="report-selector-current" aria-live="polite">
      <b>{{ selected.title }}</b>
      <span>{{ selected.description }}</span>
    </div>
  </section>
</template>

<style scoped>
.report-selector{display:grid;grid-template-columns:minmax(220px,340px) minmax(0,1fr);gap:1rem;align-items:center;padding:1rem 1.1rem;background:#f7fafb;border:1px solid #dce7ed;border-radius:14px}
.report-selector-field{display:grid;gap:.4rem;min-width:0}
.report-selector-label{font-size:.8rem;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:#526773}
.report-selector select{width:100%;min-height:44px;padding:.65rem 2.25rem .65rem .8rem;border:1px solid #b9cbd3;border-radius:9px;background:#fff;color:#153746;font:inherit;font-weight:650}
.report-selector select:focus-visible{outline:3px solid #8ad2e5;outline-offset:2px}
.report-selector-current{display:grid;gap:.2rem;min-width:0}
.report-selector-current b{font-size:1.02rem;color:#075c78}
.report-selector-current span{font-size:.9rem;line-height:1.45;color:#536976}
@media(max-width:650px){.report-selector{grid-template-columns:minmax(0,1fr);gap:.7rem;padding:.85rem}.report-selector-current span{font-size:.85rem}}
</style>
