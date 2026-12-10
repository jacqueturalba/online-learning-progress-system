<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;
use Throwable;

class AdminBulkUserController extends Controller
{
    private const HEADERS = ['name', 'email', 'role', 'serial_no', 'referred_by_serial_no', 'group', 'region'];

    public function template(Request $request)
    {
        $format = strtolower((string) $request->query('format', 'csv'));
        abort_unless(in_array($format, ['csv', 'xlsx'], true), 422, 'Choose CSV or Excel (.xlsx).');
        if ($format === 'xlsx') {
            $process = new Process([config('bulk_users.python_binary', 'python'), base_path('tools/bulk_user_xlsx.py'), '--template']);
            $process->setTimeout(20);
            $process->mustRun();
            return response($process->getOutput(), 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="bulk-users-template.xlsx"',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, "# Bulk User Upload template\r\n# Required: name, email, role. Allowed roles: student, member, admin, super_admin.\r\n# Group and Region are optional and only apply to Member, Admin, and Super Admin rows.\r\n# serial_no is optional for Admin/Member (blank generates it); leave blank for Student/Super Admin.\r\n# Only Super Admin may upload Admin or Super Admin accounts. Referring Admin or Member serial is optional for Students.\r\n# A temporary password is assigned from BULK_USER_DEFAULT_PASSWORD; every imported account must change it at first login.\r\n");
        fputcsv($stream, self::HEADERS);
        fputcsv($stream, ['Sample Student', 'student@example.test', 'student', '', '']);
        fputcsv($stream, ['Sample Member', 'member@example.test', 'member', '', '']);
        fputcsv($stream, ['Sample Admin', 'admin@example.test', 'admin', '', '']);
        fputcsv($stream, ['Sample Super Admin', 'super-admin@example.test', 'super_admin', '', '']);
        rewind($stream);
        return response(stream_get_contents($stream), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="bulk-users-template.csv"', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function preview(Request $request)
    {
        $request->validate(['file' => ['required', 'file', 'max:'.config('bulk_users.max_file_kilobytes', 3072)]]);
        $file = $request->file('file');
        $extension = strtolower($file->getClientOriginalExtension());
        abort_unless(in_array($extension, ['csv', 'xlsx'], true), 422, 'Upload a CSV or Excel .xlsx file.');
        if (! filled(config('bulk_users.default_password'))) {
            throw ValidationException::withMessages(['configuration' => 'Bulk upload is disabled until BULK_USER_DEFAULT_PASSWORD is configured.']);
        }

        $sourceRows = $extension === 'csv' ? $this->readCsv($file->getRealPath()) : $this->readXlsx($file->getRealPath());
        [$headers, $dataRows] = $this->locateTable($sourceRows);
        $records = [];
        $seenEmails = [];
        $seenSerials = [];
        $actor = $request->user();
        $maxRows = (int) config('bulk_users.max_rows', 500);
        if (count($dataRows) > $maxRows) {
            throw ValidationException::withMessages(['file' => "Import at most {$maxRows} accounts at a time."]);
        }

        foreach ($dataRows as $source) {
            $record = [];
            foreach ($headers as $index => $header) $record[$header] = trim((string) ($source['values'][$index] ?? ''));
            if (! array_filter($record, fn ($value) => $value !== '')) continue;
            $rowErrors = [];
            $name = trim($record['name'] ?? '');
            $email = strtolower(trim($record['email'] ?? ''));
            $role = strtolower(trim($record['role'] ?? ''));
            $serial = strtoupper(trim($record['serial_no'] ?? ''));
            $referringSerial = strtoupper(trim($record['referred_by_serial_no'] ?? ''));
            $userGroup = trim($record['group'] ?? '');
            $region = trim($record['region'] ?? '');
            if ($name === '' || mb_strlen($name) > 120) $rowErrors[] = 'Name is required and must be at most 120 characters.';
            if (! filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 255) $rowErrors[] = 'Enter a valid email address (up to 255 characters).';
            if (! in_array($role, ['student', 'member', 'admin', 'super_admin'], true)) $rowErrors[] = 'Role must be Student, Member, Admin, or Super Admin.';
            if (in_array($role, ['admin', 'super_admin'], true) && $actor->role !== 'super_admin') $rowErrors[] = 'Only a Super Admin can import Admin or Super Admin accounts.';
            if ($email !== '' && isset($seenEmails[$email])) $rowErrors[] = 'Email is duplicated within this file (row '.$seenEmails[$email].'). Correct the file or skip this row.';
            if ($email !== '') $seenEmails[$email] = (int) $source['row'];
            if (in_array($role, ['admin', 'member'], true)) {
                if ($serial !== '' && ! preg_match('/^[A-Z0-9][A-Z0-9-]{2,31}$/', $serial)) $rowErrors[] = 'Serial number may contain only letters, numbers, and hyphens (3–32 characters).';
                if ($serial !== '' && isset($seenSerials[$serial])) $rowErrors[] = 'Serial number is duplicated within this file (row '.$seenSerials[$serial].'). Correct the file or skip this row.';
                if ($serial !== '') $seenSerials[$serial] = (int) $source['row'];
            } elseif ($serial !== '') {
                $rowErrors[] = 'Student and Super Admin accounts must leave serial_no blank.';
            }
            if ($referringSerial !== '' && $role !== 'student') $rowErrors[] = 'A referring Member can only be assigned to a Student row.';
            if ($role === 'student' && ($userGroup !== '' || $region !== '')) $rowErrors[] = 'Group and Region are only available for Member, Admin, and Super Admin rows.';
            if (mb_strlen($userGroup) > 100 || mb_strlen($region) > 100) $rowErrors[] = 'Group and Region must be at most 100 characters.';
            $referrer = null;
            if ($referringSerial !== '') {
                $referrer = User::query()->whereIn('role', ['admin', 'member'])->where('serial_no', $referringSerial)->first();
                if (! $referrer) $rowErrors[] = 'Referring Admin or Member serial number does not match an eligible account.';
            }
            foreach (array_values(array_filter($record, fn ($value) => $value !== '')) as $value) {
                if (preg_match('/^[\s]*[=+\-@]/u', $value)) $rowErrors[] = 'Formula-like values are not accepted.';
            }

            $row = (int) $source['row'];
            $emailAccount = $email !== '' ? User::query()->whereRaw('LOWER(email) = ?', [$email])->first(['id', 'name', 'email', 'role', 'serial_no']) : null;
            $serialAccount = $serial !== '' && in_array($role, ['admin', 'member'], true)
                ? User::query()->where('serial_no', $serial)->first(['id', 'name', 'email', 'role', 'serial_no']) : null;
            $duplicateInFile = collect($rowErrors)->contains(fn ($message) => str_contains($message, 'duplicated within this file'));
            $ambiguous = $emailAccount && $serialAccount && $emailAccount->id !== $serialAccount->id;
            $matched = $emailAccount ?: $serialAccount;
            if ($matched && ($userGroup !== '' || $region !== '') && $matched->role === 'student') {
                $rowErrors[] = 'Group and Region cannot be assigned to an existing Student account.';
            }
            if ($ambiguous) $rowErrors[] = 'Email matches '.$emailAccount->name.' ('.$emailAccount->email.') while serial number matches '.$serialAccount->name.' ('.$serialAccount->email.'). This conflict cannot be updated safely; correct the file or skip the row.';
            $status = $rowErrors ? 'invalid' : ($matched ? 'attention' : 'ready');
            if ($ambiguous && ! $duplicateInFile && ! array_filter($rowErrors, fn ($message) => str_contains($message, 'required') || str_contains($message, 'valid email') || str_contains($message, 'Role must'))) $status = 'attention';
            $canUpdate = $status === 'attention' && ! $ambiguous && $matched && ! $duplicateInFile;
            $records[] = ['row' => $row, 'name' => $name, 'email' => $email, 'role' => $role,
                'group' => $role === 'student' ? null : ($userGroup !== '' ? $userGroup : null),
                'user_group' => $role === 'student' ? null : ($userGroup !== '' ? $userGroup : null), 'region' => $role === 'student' ? null : ($region !== '' ? $region : null),
                'serial_no' => $serial !== '' ? $serial : null, 'referred_by_member_id' => $referrer?->id,
                'status' => $status, 'messages' => array_values(array_unique($rowErrors)), 'decision' => null,
                'can_update' => (bool) $canUpdate, 'matched_user_id' => $canUpdate ? $matched->id : null,
                'matched_account' => $matched ? ['id' => $matched->id, 'name' => $matched->name, 'email' => $matched->email, 'role' => $matched->role, 'serial_no' => $matched->serial_no] : null,
                'update_summary' => $canUpdate ? ['name' => ['from' => $matched->name, 'to' => $name],
                    'group' => $userGroup !== '' ? ['from' => $matched->user_group, 'to' => $userGroup] : null,
                    'region' => $region !== '' ? ['from' => $matched->region, 'to' => $region] : null] : null,
            ];
        }

        if (! $records) throw ValidationException::withMessages(['file' => 'The upload contains no account rows.']);
        $token = (string) Str::uuid();
        Cache::put($this->previewKey($actor->id, $token), $records, now()->addMinutes(15));
        return response()->json([
            'preview_token' => $token,
            ...$this->previewCounts($records),
            'rows' => array_map(fn ($row) => $row + ['serial_will_be_generated' => $row['serial_no'] === null], $records),
            'expires_in_minutes' => 15,
        ]);
    }

    public function resolve(Request $request)
    {
        $data = $request->validate(['preview_token' => ['required', 'uuid'], 'row' => ['required', 'integer', 'min:1'], 'action' => ['required', 'in:update_existing,skip']]);
        $key = $this->previewKey($request->user()->id, $data['preview_token']);
        $records = Cache::get($key);
        abort_unless(is_array($records), 410, 'This preview expired. Upload the file again to review it.');
        $index = collect($records)->search(fn ($record) => $record['row'] === (int) $data['row']);
        abort_if($index === false, 404, 'That row is not part of this preview.');
        $record = $records[$index];
        if ($data['action'] === 'update_existing') abort_unless($record['status'] === 'attention' && $record['can_update'], 422, 'This row cannot be safely matched to one existing account. Correct the file or skip the row.');
        elseif (! in_array($record['status'], ['attention', 'invalid'], true)) abort(422, 'Only rows requiring attention can be skipped here.');
        $records[$index]['decision'] = $data['action'];
        Cache::put($key, $records, now()->addMinutes(15));
        return response()->json(['message' => $data['action'] === 'skip' ? 'Row marked to skip.' : 'Row will update only the existing account name.', ...$this->previewCounts($records),
            'row' => $records[$index]]);
    }

    public function confirm(Request $request)
    {
        $data = $request->validate(['preview_token' => ['required', 'uuid']]);
        $actor = $request->user();
        $key = $this->previewKey($actor->id, $data['preview_token']);
        if ($result = Cache::get($key.':result')) return response()->json($result);
        $records = Cache::get($key);
        abort_unless(is_array($records) && $records !== [], 410, 'This preview expired or was already imported. Upload the file again to create a fresh preview.');
        if (! filled(config('bulk_users.default_password'))) {
            throw ValidationException::withMessages(['configuration' => 'Bulk upload is disabled until BULK_USER_DEFAULT_PASSWORD is configured.']);
        }
        abort_unless(Cache::add($key.':consumed', true, now()->addDay()), 409, 'This import is still processing. Please check the results before trying again.');

        $password = Hash::make((string) config('bulk_users.default_password'));
        $results = [];
        foreach ($records as $record) {
            $result = ['row' => $record['row'], 'name' => $record['name'], 'email' => $record['email'], 'group' => $record['group'] ?? null, 'region' => $record['region'] ?? null, 'status' => '', 'message' => ''];
            if ($record['status'] === 'invalid') {
                $result['status'] = 'skipped'; $result['message'] = implode(' ', $record['messages']); $results[] = $result; continue;
            }
            if ($record['status'] === 'attention' && $record['decision'] === 'skip') {
                $result['status'] = 'skipped'; $result['message'] = 'Skipped by administrator.'; $results[] = $result; continue;
            }
            if ($record['status'] === 'attention' && $record['decision'] !== 'update_existing') {
                $result['status'] = 'attention'; $result['message'] = implode(' ', $record['messages']) ?: 'Choose Update Existing Account or Skip Row.'; $results[] = $result; continue;
            }
            try {
                if ($record['status'] === 'attention') {
                    DB::transaction(function () use ($record): void {
                        $existing = User::query()->lockForUpdate()->find($record['matched_user_id']);
                        if (! $existing) throw new \RuntimeException('The matched account is no longer available.');
                        if (($record['user_group'] ?? null) !== null || ($record['region'] ?? null) !== null) {
                            if (! in_array($existing->role, ['member', 'admin', 'super_admin'], true)) {
                                throw new \RuntimeException('Group and Region cannot be assigned to a Student account.');
                            }
                        }
                        $emailMatch = User::query()->whereRaw('LOWER(email) = ?', [$record['email']])->value('id');
                        $serialMatch = $record['serial_no'] ? User::query()->where('serial_no', $record['serial_no'])->value('id') : null;
                        if (($emailMatch && (int) $emailMatch !== $existing->id) || ($serialMatch && (int) $serialMatch !== $existing->id)) throw new \RuntimeException('The row now matches more than one account. Correct the file and upload it again.');
                        if ((int) ($emailMatch ?: $serialMatch) !== $existing->id) throw new \RuntimeException('The matched account changed after preview. Review a fresh preview.');
                        $changes = ['name' => $record['name']];
                        if (in_array($record['role'], ['member', 'admin', 'super_admin'], true)) {
                            if (!empty($record['user_group'])) $changes['user_group'] = $record['user_group'];
                            if (!empty($record['region'])) $changes['region'] = $record['region'];
                        }
                        $existing->forceFill($changes)->save();
                    });
                    $result['status'] = 'updated'; $result['message'] = 'Updated the supplied profile values. Email, serial number, role, password, learning history, and referral history were kept.';
                } else {
                    $user = DB::transaction(function () use ($record, $password): User {
                        if (User::query()->whereRaw('LOWER(email) = ?', [$record['email']])->exists()) throw new \RuntimeException('This email was assigned after preview. Review a fresh preview.');
                        if ($record['serial_no'] && User::query()->where('serial_no', $record['serial_no'])->exists()) throw new \RuntimeException('This serial number was assigned after preview. Review a fresh preview.');
                        $user = User::create(['name' => $record['name'], 'email' => $record['email'], 'role' => $record['role'], 'password' => $password,
                            'user_group' => $record['role'] === 'student' ? null : ($record['user_group'] ?? null),
                            'region' => $record['role'] === 'student' ? null : ($record['region'] ?? null)]);
                        $user->forceFill(['serial_no' => $record['serial_no'] ?? $user->serial_no, 'must_change_password' => true])->save();
                        if ($user->is_learner && $record['referred_by_member_id']) {
                            $referrerStillValid = User::query()->whereKey($record['referred_by_member_id'])->whereIn('role', ['admin', 'member'])->exists();
                            if (! $referrerStillValid) throw new \RuntimeException('The referring account changed after preview. Review a fresh preview.');
                            $user->forceFill(['referred_by_member_id' => $record['referred_by_member_id']])->save();
                        }
                        return $user;
                    });
                    $result['status'] = 'imported'; $result['message'] = 'Account created.';
                    $result['email'] = $user->email; $result['role'] = $user->role; $result['serial_no'] = $user->serial_no;
                    $result['group'] = $user->user_group; $result['region'] = $user->region;
                }
            } catch (Throwable $exception) {
                $result['status'] = 'failed';
                $result['message'] = $exception instanceof \RuntimeException ? $exception->getMessage() : 'This row could not be saved. Review the account details and try again with a fresh upload.';
            }
            $results[] = $result;
        }

        $summary = ['total_rows' => count($records), 'imported_count' => count(array_filter($results, fn ($row) => $row['status'] === 'imported')),
            'updated_count' => count(array_filter($results, fn ($row) => $row['status'] === 'updated')),
            'skipped_count' => count(array_filter($results, fn ($row) => $row['status'] === 'skipped')),
            'attention_count' => count(array_filter($results, fn ($row) => $row['status'] === 'attention')),
            'failed_count' => count(array_filter($results, fn ($row) => $row['status'] === 'failed')),
            'created_count' => count(array_filter($results, fn ($row) => $row['status'] === 'imported')), 'results' => $results];
        Cache::put($key.':result', $summary, now()->addDay());
        Cache::forget($key);
        return response()->json($summary);
    }

    public function downloadResults(Request $request, string $token)
    {
        abort_unless(Str::isUuid($token), 404);
        $summary = Cache::get($this->previewKey($request->user()->id, $token).':result');
        abort_unless(is_array($summary), 404, 'Import results are no longer available.');
        return app(\App\Services\ReportCsvExporter::class)->download('bulk-user-import-results.csv', [
            ['key' => 'row', 'label' => 'File row'], ['key' => 'name', 'label' => 'Name'], ['key' => 'email', 'label' => 'Email'],
            ['key' => 'group', 'label' => 'Group'], ['key' => 'region', 'label' => 'Region'],
            ['key' => 'role', 'label' => 'Role'], ['key' => 'status', 'label' => 'Result'], ['key' => 'message', 'label' => 'Details'],
        ], $summary['results']);
    }

    private function previewCounts(array $records): array
    {
        $ready = count(array_filter($records, fn ($row) => $row['status'] === 'ready'));
        $attention = count(array_filter($records, fn ($row) => $row['status'] === 'attention'));
        $invalid = count(array_filter($records, fn ($row) => $row['status'] === 'invalid'));
        return ['total_rows' => count($records), 'ready_count' => $ready, 'attention_count' => $attention, 'invalid_count' => $invalid,
            'valid_count' => $ready, 'error_count' => $attention + $invalid];
    }

    private function previewKey(int $userId, string $token): string { return 'bulk-user-preview:'.$userId.':'.$token; }

    private function readCsv(string $path): array
    {
        $stream = fopen($path, 'rb');
        if (!$stream) throw ValidationException::withMessages(['file' => 'The CSV file could not be opened.']);
        $rows = [];
        $rowNumber = 0;
        while (($values = fgetcsv($stream, 100000, ',')) !== false) {
            $rowNumber++;
            if ($rowNumber === 1 && isset($values[0])) $values[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $values[0]);
            $rows[] = ['row' => $rowNumber, 'values' => array_map(fn ($value) => trim((string) $value), $values)];
        }
        fclose($stream);
        return $rows;
    }

    private function readXlsx(string $path): array
    {
        $process = new Process([config('bulk_users.python_binary', 'python'), base_path('tools/bulk_user_xlsx.py'), $path]);
        $process->setTimeout(20);
        $process->run();
        $result = json_decode($process->getOutput(), true);
        if (!$process->isSuccessful() || !is_array($result) || isset($result['error'])) {
            throw ValidationException::withMessages(['file' => is_string($result['error'] ?? null) ? $result['error'] : 'The .xlsx workbook could not be read safely.']);
        }
        return $result;
    }

    private function locateTable(array $rows): array
    {
        foreach ($rows as $index => $row) {
            $values = array_map(fn ($value) => strtolower(trim((string) $value)), $row['values'] ?? []);
            if (isset($values[0]) && str_starts_with($values[0], '#')) continue;
        $aliases = ['serial number' => 'serial_no', 'serial no' => 'serial_no', 'referring member serial no' => 'referred_by_serial_no', 'referring member serial number' => 'referred_by_serial_no', 'user group' => 'group'];
            $headers = array_map(fn ($header) => $aliases[$header] ?? str_replace(' ', '_', $header), $values);
            if (in_array('name', $headers, true) && in_array('email', $headers, true) && in_array('role', $headers, true)) {
                if (count(array_intersect(self::HEADERS, $headers)) !== count(array_unique(array_intersect(self::HEADERS, $headers)))) {
                    throw ValidationException::withMessages(['file' => 'The upload contains duplicate column headers.']);
                }
                return [$headers, array_slice($rows, $index + 1)];
            }
        }
        throw ValidationException::withMessages(['file' => 'Include a header row with name, email, and role columns.']);
    }
}
