export type OfflineLessonProgress = {
  studentId: number; lessonId: number; durationSeconds: number; positionSeconds: number;
  watchedIntervals: Array<[number, number]>; playbackSessionId: string; updateId: string;
  offlineWatchedIntervals?: Array<[number, number]>;
  sequence: number; baseRevision: number; updatedAt: number; pending: boolean; syncStatus: 'pending' | 'synced' | 'conflict';
};

const databaseName = 'student-lesson-progress-v1';
const storeName = 'progress';

function openDatabase(): Promise<IDBDatabase> {
  if (!('indexedDB' in window)) return Promise.reject(new Error('This browser does not support local lesson progress storage.'));
  return new Promise((resolve, reject) => {
    const request = indexedDB.open(databaseName, 1);
    request.onupgradeneeded = () => { if (!request.result.objectStoreNames.contains(storeName)) request.result.createObjectStore(storeName, { keyPath: ['studentId', 'lessonId'] }); };
    request.onsuccess = () => resolve(request.result);
    request.onerror = () => reject(request.error || new Error('Local lesson progress storage is unavailable.'));
  });
}

async function transact<T>(mode: IDBTransactionMode, action: (store: IDBObjectStore) => IDBRequest<T>): Promise<T> {
  const db = await openDatabase();
  return new Promise<T>((resolve, reject) => {
    const tx = db.transaction(storeName, mode);
    const request = action(tx.objectStore(storeName));
    request.onsuccess = () => resolve(request.result);
    request.onerror = () => reject(request.error || new Error('Local lesson progress could not be saved.'));
    tx.oncomplete = () => db.close();
    tx.onerror = () => { db.close(); reject(tx.error || new Error('Local lesson progress could not be saved.')); };
  });
}

export async function readLocalProgress(studentId: number, lessonId: number) {
  return await transact<OfflineLessonProgress | undefined>('readonly', store => store.get([studentId, lessonId]));
}

function mergeIntervals(intervals: Array<[number, number]>): Array<[number, number]> {
  const merged: Array<[number, number]> = [];
  for (const interval of intervals.filter(([start, end]) => Number.isFinite(start) && Number.isFinite(end) && start >= 0 && end > start).sort((a, b) => a[0] - b[0])) {
    const last = merged[merged.length - 1];
    if (last && interval[0] <= last[1] + 1) last[1] = Math.max(last[1], interval[1]);
    else merged.push([...interval]);
  }
  return merged;
}

export async function saveLocalProgress(input: Omit<OfflineLessonProgress, 'playbackSessionId' | 'updateId' | 'sequence' | 'updatedAt' | 'pending' | 'syncStatus' | 'offlineWatchedIntervals'> & { offlinePlayback?: boolean }) {
  const db = await openDatabase();
  return new Promise<OfflineLessonProgress>((resolve, reject) => {
    const tx = db.transaction(storeName, 'readwrite');
    const store = tx.objectStore(storeName);
    const get = store.get([input.studentId, input.lessonId]);
    let record: OfflineLessonProgress;
    get.onsuccess = () => {
      const { offlinePlayback, ...progressInput } = input;
      const previous = get.result as OfflineLessonProgress | undefined;
      const merged = mergeIntervals([...(previous?.watchedIntervals || []), ...input.watchedIntervals]);
      const offlineWatchedIntervals = mergeIntervals([...(previous?.offlineWatchedIntervals || []), ...(offlinePlayback ? input.watchedIntervals : [])]);
      record = {
        ...progressInput, playbackSessionId: tabSessionId, updateId: uniqueId(), watchedIntervals: merged, offlineWatchedIntervals,
        sequence: (previous?.sequence || 0) + 1, updatedAt: Date.now(), pending: true, syncStatus: 'pending',
      };
      store.put(record);
    };
    tx.oncomplete = () => { db.close(); resolve(record!); };
    tx.onerror = () => { db.close(); reject(tx.error || new Error('Local lesson progress could not be saved.')); };
    tx.onabort = () => { db.close(); reject(tx.error || new Error('Local lesson progress could not be saved.')); };
  });
}

function uniqueId() {
  return typeof crypto.randomUUID === 'function' ? crypto.randomUUID() : `${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

// Module lifetime is one browser tab; unlike sessionStorage this is not cloned into a second tab.
const tabSessionId = uniqueId();

export async function pendingLocalProgress(studentId: number) {
  const all = await transact<OfflineLessonProgress[]>('readonly', store => store.getAll());
  return all.filter(item => item.studentId === studentId && item.pending).map(item => ({
    ...item, baseRevision: item.baseRevision || 0, syncStatus: item.syncStatus || 'pending',
  })).sort((a, b) => a.updatedAt - b.updatedAt);
}

export async function acknowledgeLocalProgress(record: OfflineLessonProgress) {
  const db = await openDatabase();
  return new Promise<void>((resolve, reject) => {
    const tx = db.transaction(storeName, 'readwrite');
    const store = tx.objectStore(storeName);
    const get = store.get([record.studentId, record.lessonId]);
    get.onsuccess = () => {
      const latest = get.result as OfflineLessonProgress | undefined;
      if (latest?.sequence === record.sequence) store.put({ ...latest, pending: false, syncStatus: 'synced' });
    };
    tx.oncomplete = () => { db.close(); resolve(); };
    tx.onerror = () => { db.close(); reject(tx.error || new Error('The synchronization result could not be saved locally.')); };
  });
}

export async function markLocalConflict(record: OfflineLessonProgress) {
  const db = await openDatabase();
  return new Promise<void>((resolve, reject) => {
    const tx = db.transaction(storeName, 'readwrite');
    const store = tx.objectStore(storeName);
    const get = store.get([record.studentId, record.lessonId]);
    get.onsuccess = () => {
      const latest = get.result as OfflineLessonProgress | undefined;
      if (latest?.sequence === record.sequence) store.put({ ...latest, pending: false, syncStatus: 'conflict' });
    };
    tx.oncomplete = () => { db.close(); resolve(); };
    tx.onerror = () => { db.close(); reject(tx.error || new Error('The synchronization conflict could not be saved locally.')); };
  });
}
