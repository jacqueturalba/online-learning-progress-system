<script setup lang="ts">
import { computed, ref, watch } from 'vue';
type Option={value:string;label:string};
const props=withDefaults(defineProps<{modelValue:string;options:Option[];disabled?:boolean;placeholder?:string}>(),{disabled:false,placeholder:'Choose an option'});
const emit=defineEmits<{(event:'update:modelValue',value:string):void;(event:'change'):void}>();
const open=ref(false), search=ref('');
const selectedLabel=computed(()=>props.options.find(option=>option.value===props.modelValue)?.label||'');
const visibleOptions=computed(()=>{const term=search.value.trim().toLocaleLowerCase();return term?props.options.filter(option=>option.label.toLocaleLowerCase().includes(term)):props.options});
watch(()=>props.modelValue,()=>{if(!open.value)search.value=''});
function choose(option:Option){emit('update:modelValue',option.value);emit('change');search.value='';open.value=false}
function close(){open.value=false;search.value=''}
function keydown(event:KeyboardEvent){if(event.key==='Escape'){close();return}if(event.key==='Enter'&&open.value&&visibleOptions.value.length===1){event.preventDefault();choose(visibleOptions.value[0])}}
function handleFocusOut(event:FocusEvent){if(!event.currentTarget || !(event.currentTarget as HTMLElement).contains(event.relatedTarget as Node|null))close()}
</script>
<template><div class="report-search-select" @focusout="handleFocusOut"><input type="search" role="combobox" aria-autocomplete="list" :aria-expanded="open" :disabled="disabled" :placeholder="placeholder" :value="open?search:selectedLabel" @focus="open=true;search=''" @input="search=($event.target as HTMLInputElement).value;open=true" @keydown="keydown"><div v-if="open" class="report-search-options" role="listbox"><button v-for="option in visibleOptions" :key="option.value" type="button" role="option" :aria-selected="option.value===modelValue" @mousedown.prevent="choose(option)">{{ option.label }}</button><p v-if="!visibleOptions.length" class="report-search-empty">No matching options found.</p></div></div></template>
<style scoped>
.report-search-select{position:relative;min-width:0}.report-search-select input{width:100%;min-width:0;box-sizing:border-box;padding:.55rem .65rem;border:1px solid #c8d5dc;border-radius:8px;background:#fff;font:inherit;color:inherit}.report-search-select input:focus-visible{outline:3px solid #05a1d855;outline-offset:1px}.report-search-options{position:absolute;z-index:30;top:calc(100% + 3px);left:0;right:0;max-height:240px;overflow:auto;padding:.25rem;background:#fff;border:1px solid #c8d5dc;border-radius:9px;box-shadow:0 8px 24px #17323d24}.report-search-options button{display:block;width:100%;padding:.5rem .6rem;border:0;border-radius:6px;background:transparent;text-align:left;font:inherit;color:inherit;cursor:pointer}.report-search-options button:hover,.report-search-options button[aria-selected=true]{background:#eaf7fb;color:#075c78}.report-search-options button:focus-visible{outline:2px solid #05a1d8;outline-offset:-2px}.report-search-empty{margin:0;padding:.6rem;color:#617782;font-size:.85rem}
</style>
