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
    private const HEADERS = ['name', 'email', 'role', 'serial_no', 'referred_by_serial_no'];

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
        fwrite($stream, "# Bulk User Upload template\r\n# Required: name, email, role. Allowed roles: student, member, admin, super_admin.\r\n# serial_no is optional for Admin/Member (blank generates it); leave blank for Student/Super Admin.\r\n# Only Super Admin may upload Admin or Super Admin accounts. Referring Admin or Member serial is optional for Students.\r\n# A temporary password is assigned from BULK_USER_DEFAULT_PASSWORD; every imported account must change it at first login.\r\n");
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
        $errors = [];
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
            if ($name === '' || mb_strlen($name) > 120) $rowErrors[] = 'Name is required and must be at most 120 characters.';
            if (! filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 255) $rowErrors[] = 'Enter a valid email address (up to 255 characters).';
            if (! in_array($role, ['student', 'member', 'admin', 'super_admin'], true)) $rowErrors[] = 'Role must be Student, Member, Admin, or Super Admin.';
            if (in_array($role, ['admin', 'super_admin'], true) && $actor->role !== 'super_admin') $rowErrors[] = 'Only a Super Admin can import Admin or Super Admin accounts.';
            if (isset($seenEmails[$email])) $rowErrors[] = 'Email is duplicated within this file.';
            if ($email !== '' && User::query()->whereRaw('LOWER(email) = ?', [$email])->exists()) $rowErrors[] = 'Email already belongs to an account.';
            $seenEmails[$email] = true;
            if (in_array($role, ['admin', 'member'], true)) {
                if ($serial !== '' && ! preg_match('/^[A-Z0-9][A-Z0-9-]{2,31}$/', $serial)) $rowErrors[] = 'Serial number may contain only letters, numbers, and hyphens (3–32 characters).';
                if ($serial !== '' && isset($seenSerials[$serial])) $rowErrors[] = 'Serial number is duplicated within this file.';
                if ($serial !== '' && User::query()->where('serial_no', $serial)->exists()) $rowErrors[] = 'Serial number already belongs to an account.';
                if ($serial !== '') $seenSerials[$serial] = true;
            } elseif ($serial !== '') {
                $rowErrors[] = 'Student and Super Admin accounts must leave serial_no blank.';
            }
            if ($referringSerial !== '' && $role !== 'student') $rowErrors[] = 'A referring Member can only be assigned to a Student row.';
            $referrer = null;
            if ($referringSerial !== '') {
                $referrer = User::query()->whereIn('role', ['admin', 'member'])->where('serial_no', $referringSerial)->first();
                if (! $referrer) $rowErrors[] = 'Referring Admin or Member serial number does not match an eligible account.';
            }
            foreach (array_values(array_filter($record, fn ($value) => $value !== '')) as $value) {
                if (preg_match('/^[=+@]/', ltrim($value))) $rowErrors[] = 'Formula-like values are not accepted.';
            }

            $row = (int) $source['row'];
            if ($rowErrors) {
                $errors[] = ['row' => $row, 'email' => $email ?: null, 'messages' => array_values(array_unique($rowErrors))];
            } else {
                $records[] = ['row' => $row, 'name' => $name, 'email' => $email, 'role' => $role,
                    'serial_no' => $serial !== '' ? $serial : null,
                    'referred_by_member_id' => $referrer?->id,
                ];
            }
        }

        if (!$records && !$errors) throw ValidationException::withMessages(['file' => 'The upload contains no account rows.']);
        $token = null;
        if (!$errors) {
            $token = (string) Str::uuid();
            Cache::put($this->previewKey($actor->id, $token), $records, now()->addMinutes(15));
        }
        return response()->json([
            'preview_token' => $token,
            'valid_count' => count($records),
            'error_count' => count($errors),
            'errors' => $errors,
            'rows' => array_map(fn ($row) => ['row' => $row['row'], 'name' => $row['name'], 'email' => $row['email'], 'role' => $row['role'], 'serial_no' => $row['serial_no'] ?: null, 'serial_will_be_generated' => $row['serial_no'] === null], $records),
            'expires_in_minutes' => 15,
        ]);
    }

    public function confirm(Request $request)
    {
        $data = $request->validate(['preview_token' => ['required', 'uuid']]);
        $actor = $request->user();
        $key = $this->previewKey($actor->id, $data['preview_token']);
        $records = Cache::get($key);
        abort_unless(is_array($records) && $records !== [], 410, 'This preview expired or was already imported. Upload the file again to create a fresh preview.');
        if (! filled(config('bulk_users.default_password'))) {
            throw ValidationException::withMessages(['configuration' => 'Bulk upload is disabled until BULK_USER_DEFAULT_PASSWORD is configured.']);
        }
        abort_unless(Cache::add($key.':consumed', true, now()->addMinutes(15)), 409, 'This import preview has already been submitted.');

        try {
            $summary = DB::transaction(function () use ($records): array {
                $password = Hash::make((string) config('bulk_users.default_password'));
                $created = [];
                foreach ($records as $record) {
                    if (User::query()->whereRaw('LOWER(email) = ?', [$record['email']])->exists()) {
                        throw ValidationException::withMessages(['import' => "Email {$record['email']} was created after preview. Upload a fresh file and review it again."]);
                    }
                    if ($record['serial_no'] && User::query()->where('serial_no', $record['serial_no'])->exists()) {
                        throw ValidationException::withMessages(['import' => "Serial number {$record['serial_no']} was assigned after preview. Upload a fresh file and review it again."]);
                    }
                    $user = User::create(['name' => $record['name'], 'email' => $record['email'], 'role' => $record['role'], 'password' => $password]);
                    $user->forceFill(['serial_no' => $record['serial_no'] ?? $user->serial_no, 'must_change_password' => true])->save();
                    if ($user->role === 'student' && $record['referred_by_member_id']) {
                        $memberStillValid = User::query()->whereKey($record['referred_by_member_id'])->whereIn('role', ['admin', 'member'])->exists();
                        abort_unless($memberStillValid, 409, 'A referring Admin or Member changed before import confirmation. Upload a fresh file.');
                        $user->forceFill(['referred_by_member_id' => $record['referred_by_member_id']])->save();
                    }
                    $created[] = ['email' => $user->email, 'role' => $user->role, 'serial_no' => $user->serial_no];
                }
                return ['created_count' => count($created), 'created' => $created,
                    'counts_by_role' => collect($created)->countBy('role')->all()];
            });
            Cache::forget($key);
            return response()->json($summary);
        } catch (Throwable $exception) {
            Cache::forget($key.':consumed');
            throw $exception;
        }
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
            $aliases = ['serial number' => 'serial_no', 'serial no' => 'serial_no', 'referring member serial no' => 'referred_by_serial_no', 'referring member serial number' => 'referred_by_serial_no'];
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
