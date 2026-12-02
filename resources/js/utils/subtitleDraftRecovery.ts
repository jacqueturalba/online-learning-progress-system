export type SubtitleRecoveryDraft = {
  cueId: string;
  revision: number;
  startText: string;
  endText: string;
  textDraft: string;
  selectedIndex: number;
  savedAt: string;
};

export function subtitleRecoveryKey(identity: { lessonId: number; userId?: number; trackId?: number | null; generationUuid?: string; language?: string; operationId?: number | null }): string {
  const source = identity.trackId ? `track-${identity.trackId}` : `generation-${identity.generationUuid || 'unknown'}-${identity.language || 'en'}-${identity.operationId || 'none'}`;
  return `subtitle-editor-draft:${identity.userId ?? 'account'}:${identity.lessonId}:${source}`;
}

export function readSubtitleRecoveryDraft(storage: Pick<Storage, 'getItem'>, key: string): SubtitleRecoveryDraft | null {
  try {
    const value = storage.getItem(key);
    if (!value) return null;
    const parsed = JSON.parse(value) as SubtitleRecoveryDraft;
    return typeof parsed.cueId === 'string' && Number.isInteger(parsed.revision)
      && typeof parsed.startText === 'string' && typeof parsed.endText === 'string'
      && typeof parsed.textDraft === 'string' && Number.isInteger(parsed.selectedIndex)
      ? parsed : null;
  } catch {
    return null;
  }
}

export function writeSubtitleRecoveryDraft(storage: Pick<Storage, 'setItem'>, key: string, draft: SubtitleRecoveryDraft): boolean {
  try { storage.setItem(key, JSON.stringify(draft)); return true; }
  catch { return false; }
}

export function clearSubtitleRecoveryDraft(storage: Pick<Storage, 'removeItem'>, key: string): void {
  try { storage.removeItem(key); } catch { /* Recovery storage can be unavailable in private browsing. */ }
}

export function recoveryMatchesCue(draft: SubtitleRecoveryDraft, cue: { id: string; revision: number }): boolean {
  return draft.cueId === cue.id && draft.revision === cue.revision;
}
