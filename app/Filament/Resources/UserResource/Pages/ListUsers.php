<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Imports\MemberImporter;
use App\Filament\Resources\UserResource\UserResource;
use App\Models\Member;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\ImportAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListUsers extends ListRecords
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label(__('users.create_action')),
            ImportAction::make()
                ->importer(MemberImporter::class)
                ->label('Import CSV Siswa/Guru')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('info'),
            Action::make('downloadTemplateCsv')
                ->label(__('common.template_csv'))
                ->icon('heroicon-o-document-arrow-down')
                ->color('gray')
                ->action(function () {
                    $headers = ['code', 'name', 'group', 'member_type', 'birth_date'];
                    $rows = [
                        ['1001', 'Budi Santoso', 'X TJKT A', 'student', '2009-05-14'],
                        ['1002', 'Siti Aminah', 'X TJKT B', 'student', '2009-08-21'],
                        ['G001', 'Ahmad Fauzi', 'GURU', 'teacher', '1986-04-12'],
                        ['K001', 'Dedi Kurniawan', 'KARYAWAN', 'employee', '1990-07-05'],
                    ];

                    return response()->streamDownload(function () use ($headers, $rows) {
                        $out = fopen('php://output', 'w');
                        fwrite($out, "\xEF\xBB\xBF");
                        fputcsv($out, $headers, ';');

                        foreach ($rows as $row) {
                            fputcsv($out, $row, ';');
                        }

                        fclose($out);
                    }, 'template-import-akun-tjkt.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
                }),
        ];
    }

    public function getTabs(): array
    {
        $actor = auth()->user();
        $isToolman = $actor?->isToolman() ?? false;

        $baseQuery = fn (): Builder => UserResource::getEloquentQuery();

        $tabs = [
            'semua' => Tab::make('Semua')
                ->badge(fn (): int => $baseQuery()->count()),
        ];

        if ($isToolman) {
            $tabs['prakerin'] = Tab::make('Admin Prakerin')
                ->badge(fn (): int => $baseQuery()->where('role', 'assistant')->count())
                ->badgeColor('success')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('role', 'assistant'));
        } else {
            $tabs['pengelola'] = Tab::make('Pengelola')
                ->badge(fn (): int => $baseQuery()->whereIn('role', ['superadmin', 'admin', 'staff', 'assistant'])->count())
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('role', ['superadmin', 'admin', 'staff', 'assistant']));
        }

        $tabs['guru_karyawan'] = Tab::make('Guru & Karyawan')
            ->badge(fn (): int => $baseQuery()
                ->whereIn('role', ['users', 'assistant'])
                ->whereHas('member', fn (Builder $m): Builder => $m->whereIn('member_type', [Member::TYPE_TEACHER, Member::TYPE_EMPLOYEE]))
                ->count())
            ->badgeColor('info')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->whereIn('role', ['users', 'assistant'])
                ->whereHas('member', fn (Builder $m): Builder => $m->whereIn('member_type', [Member::TYPE_TEACHER, Member::TYPE_EMPLOYEE])));

        $tabs['siswa'] = Tab::make('Siswa')
            ->badge(fn (): int => $baseQuery()
                ->whereIn('role', ['users', 'assistant'])
                ->whereHas('member', fn (Builder $m): Builder => $m->where('member_type', Member::TYPE_STUDENT))
                ->count())
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->whereIn('role', ['users', 'assistant'])
                ->whereHas('member', fn (Builder $m): Builder => $m->where('member_type', Member::TYPE_STUDENT)));

        return $tabs;
    }
}
