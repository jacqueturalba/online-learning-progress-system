import test from 'node:test';
import assert from 'node:assert/strict';
import { reconcileServerDraft } from '../../resources/js/utils/subtitleDrafts.ts';
import { clearSubtitleRecoveryDraft, readSubtitleRecoveryDraft, recoveryMatchesCue, subtitleRecoveryKey, writeSubtitleRecoveryDraft } from '../../resources/js/utils/subtitleDraftRecovery.ts';

test('replaces an empty queued draft when the transcript arrives', () => {
  const drafts = {};
  const serverValues = {};
  reconcileServerDraft(drafts, serverValues, 3, '');
  reconcileServerDraft(drafts, serverValues, 3, 'Transcript text from the completed operation.');

  assert.equal(drafts[3], 'Transcript text from the completed operation.');
});

test('refreshes changed server text when the admin has not edited the draft', () => {
  const drafts = {};
  const serverValues = {};
  reconcileServerDraft(drafts, serverValues, 3, 'First server text');
  reconcileServerDraft(drafts, serverValues, 3, 'Updated server text');

  assert.equal(drafts[3], 'Updated server text');
});

test('preserves unsaved admin edits during background refreshes', () => {
  const drafts = {};
  const serverValues = {};
  reconcileServerDraft(drafts, serverValues, 3, 'Server text');
  drafts[3] = 'Admin edit not saved';
  reconcileServerDraft(drafts, serverValues, 3, 'Server text after refresh');

  assert.equal(drafts[3], 'Admin edit not saved');
  assert.equal(serverValues[3], 'Server text after refresh');
});

test('recovers an unsaved cue draft only when its exact cue revision is still current', () => {
  const values = new Map();
  const storage = { getItem: key => values.get(key) ?? null, setItem: (key, value) => values.set(key, value), removeItem: key => values.delete(key) };
  const key = subtitleRecoveryKey({ lessonId: 14, generationUuid: 'generation-a', language: 'en' });
  assert.notEqual(key, subtitleRecoveryKey({ userId: 52, lessonId: 14, generationUuid: 'generation-a', language: 'en' }));
  const draft = { cueId: 'cue-a', revision: 3, startText: '00:00:01.200', endText: '00:00:02.400', textDraft: 'Updated wording', selectedIndex: 0, savedAt: '2026-12-02T00:00:00.000Z' };

  assert.equal(writeSubtitleRecoveryDraft(storage, key, draft), true);
  const recovered = readSubtitleRecoveryDraft(storage, key);
  assert.deepEqual(recovered, draft);
  assert.equal(recoveryMatchesCue(recovered, { id: 'cue-a', revision: 3 }), true);
  assert.equal(recoveryMatchesCue(recovered, { id: 'cue-a', revision: 4 }), false);
  assert.equal(recoveryMatchesCue(recovered, { id: 'cue-b', revision: 3 }), false);

  clearSubtitleRecoveryDraft(storage, key);
  assert.equal(readSubtitleRecoveryDraft(storage, key), null);
});
