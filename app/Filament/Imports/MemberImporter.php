<?php

namespace App\Filament\Imports;

use App\Models\Member;
use App\Services\MemberAccountSync;
use Carbon\Carbon;
use Filament\Actions\Imports\ImportColumn;
use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\Models\Import;

class MemberImporter extends Importer
{
    protected static ?string $model = Member::class;

    public static function getColumns(): array
    {
        return [
            ImportColumn::make('code')
                ->label(__('members.import_col_code'))
                ->rules(['nullable', 'string', 'max:64'])
                ->examples(['1001', ''])
                ->fillRecordUsing(fn () => null),

            ImportColumn::make('name')
                ->label(__('members.import_col_name'))
                ->requiredMapping()
                ->rules(['required', 'string', 'max:255'])
                ->examples(['Budi Santoso'])
                ->fillRecordUsing(fn () => null),

            ImportColumn::make('group')
                ->label(__('members.import_col_group'))
                ->requiredMapping()
                ->rules(['required', 'string', 'max:255'])
                ->examples(['X TJKT A', 'GURU', 'KARYAWAN'])
                ->fillRecordUsing(fn () => null),

            ImportColumn::make('member_type')
                ->label(__('members.import_col_member_type'))
                ->rules(['nullable', 'string', 'max:20'])
                ->examples(['student', 'teacher', 'employee'])
                ->fillRecordUsing(fn () => null),

            ImportColumn::make('birth_date')
                ->label(__('members.import_col_birth_date'))
                ->rules(['nullable', 'string', 'max:32'])
                ->examples(['2009-05-14', '14/05/2009'])
                ->fillRecordUsing(fn () => null),

            ImportColumn::make('password')
                ->label(__('members.import_col_password'))
                ->rules(['nullable', 'string', 'max:255'])
                ->examples(['14052009'])
                ->fillRecordUsing(fn () => null),
        ];
    }

    public function resolveRecord(): ?Member
    {
        $name = trim((string) ($this->data['name'] ?? ''));
        $rawGroup = trim((string) ($this->data['group'] ?? ''));
        $code = trim((string) ($this->data['code'] ?? ''));
        $memberType = MemberAccountSync::normalizeMemberType((string) ($this->data['member_type'] ?? ''));
        $birthDate = self::parseBirthDate((string) ($this->data['birth_date'] ?? ''));

        if ($name === '' || $rawGroup === '') {
            return null;
        }

        $group = MemberAccountSync::ensureGroupExists($rawGroup) ?? $rawGroup;

        if ($code !== '') {
            $member = Member::firstOrNew(['code' => $code]);
            $member->fill([
                'name' => $name,
                'group' => $group,
                'member_type' => $memberType,
                'birth_date' => $birthDate,
                'aktif' => true,
            ]);
            $member->save();

            $explicitPassword = trim((string) ($this->data['password'] ?? ''));

            MemberAccountSync::provisionAccountForMember(
                $member,
                explicitPassword: $explicitPassword !== '' ? $explicitPassword : null,
                forcePasswordChange: true,
                resetExistingPassword: false,
                syncPendingInitialPassword: true,
            );

            return $member;
        }

        return new Member([
            'name' => $name,
            'group' => $group,
            'member_type' => $memberType,
            'birth_date' => $birthDate,
            'aktif' => true,
        ]);
    }

    public static function parseBirthDate(string $raw): ?string
    {
        $raw = trim(preg_replace('/\s+/', ' ', $raw) ?? '');
        if ($raw === '') {
            return null;
        }

        // Dukungan angka serial tanggal Excel (cth: 39901 -> 2009-03-29) untuk rentang tahun 1950–2050
        if (preg_match('/^\d{5}$/', $raw)) {
            $serial = (int) $raw;
            if ($serial >= 18264 && $serial <= 55153) {
                return Carbon::create(1899, 12, 30)->addDays($serial)->format('Y-m-d');
            }
        }

        // Normalisasi nama bulan bahasa Indonesia (lengkap & singkatan umum) ke bahasa Inggris
        $indoMonths = [
            '/\bjanuari\b/i' => 'January',
            '/\bfebruari\b/i' => 'February',
            '/\bpebruari\b/i' => 'February',
            '/\bmaret\b/i' => 'March',
            '/\bapril\b/i' => 'April',
            '/\bmei\b/i' => 'May',
            '/\bjuni\b/i' => 'June',
            '/\bjuli\b/i' => 'July',
            '/\bagustus\b/i' => 'August',
            '/\bseptember\b/i' => 'September',
            '/\boktober\b/i' => 'October',
            '/\bnovember\b/i' => 'November',
            '/\bnopember\b/i' => 'November',
            '/\bdesember\b/i' => 'December',
            '/\bpeb\b/i' => 'Feb',
            '/\bagu\b/i' => 'Aug',
            '/\bagt\b/i' => 'Aug',
            '/\bokt\b/i' => 'Oct',
            '/\bnop\b/i' => 'Nov',
            '/\bdes\b/i' => 'Dec',
        ];
        $normalized = (string) preg_replace(array_keys($indoMonths), array_values($indoMonths), $raw);

        // Prioritaskan format ISO & Indonesia (hari/bulan/tahun), baru fallback ke m/d/Y bila hari > 12 (anti-overflow!)
        $strictFormats = [
            '!Y-m-d',
            '!Y/m/d',
            '!d/m/Y',
            '!j/n/Y',
            '!d-m-Y',
            '!j-n-Y',
            '!d.m.Y',
            '!j.n.Y',
            '!dmY',
            '!j F Y',
            '!d F Y',
            '!j M Y',
            '!d M Y',
            '!d-M-Y',
            '!j-M-Y',
            '!m/d/Y',
            '!n/j/Y',
            '!m-d-Y',
            '!n-j-Y',
        ];

        foreach ($strictFormats as $format) {
            try {
                $parsed = Carbon::createFromFormat($format, $normalized);
                $errors = Carbon::getLastErrors();
                $hasErrors = is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0);

                if ($parsed !== false && ! $hasErrors && $parsed->year >= 1940 && $parsed->year <= (int) date('Y')) {
                    return $parsed->format('Y-m-d');
                }
            } catch (\Throwable) {
                // coba format berikutnya
            }
        }

        try {
            $parsed = Carbon::parse($normalized);
            if ($parsed->year >= 1940 && $parsed->year <= (int) date('Y')) {
                return $parsed->format('Y-m-d');
            }

            return null;
        } catch (\Throwable) {
            return null;
        }
    }

    public static function getCompletedNotificationBody(Import $import): string
    {
        $body = __('members.import_completed', ['success' => number_format($import->successful_rows)]);

        if ($failed = $import->getFailedRowsCount()) {
            $body .= __('members.import_failed_suffix', ['failed' => number_format($failed)]);
        }

        return $body.'.';
    }
}
