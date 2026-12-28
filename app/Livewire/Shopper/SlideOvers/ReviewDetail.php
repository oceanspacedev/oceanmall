<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\SlideOvers;

use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Shopper\Livewire\SlideOvers\ReviewDetail as ShopperReviewDetail;

final class ReviewDetail extends ShopperReviewDetail
{
    /** What the button does is what it said when the panel opened, whatever a colleague decided since. */
    #[Locked]
    public bool $approve = true;

    public function mount(): void
    {
        parent::mount();

        $this->approve = ! $this->review->approved;
    }

    public function approvedAction(): Action
    {

        return parent::approvedAction()
            ->label($this->approve ? 'Setujui dan tampilkan' : 'Sembunyikan dari toko')
            ->color($this->approve ? 'primary' : 'gray')
            ->action(function (): void {
                $this->review->updatedApproved($this->approve);

                Notification::make()
                    ->title($this->approve ? 'Ulasan tampil di toko' : 'Ulasan disembunyikan dari toko')
                    ->success()
                    ->send();

                $this->redirectRoute(name: 'shopper.reviews.index', navigate: true);
            });
    }

    public function dismissReports(): void
    {
        $this->authorize('edit_reviews');

        DB::table('review_reports')
            ->where('review_id', $this->review->id)
            ->delete();

        Notification::make()
            ->title('Daftar laporan ulasan dibersihkan.')
            ->success()
            ->send();
    }

    public function render(): View
    {
        $reports = DB::table('review_reports')
            ->leftJoin('users', 'users.id', '=', 'review_reports.user_id')
            ->where('review_reports.review_id', $this->review->id)
            ->orderByDesc('review_reports.created_at')
            ->get([
                'review_reports.id',
                'review_reports.reason',
                'review_reports.created_at',
                'users.first_name',
                'users.last_name',
                'users.email',
            ])
            ->map(static function (object $row): array {
                $name = trim(implode(' ', array_filter([
                    $row->first_name ?? null,
                    $row->last_name ?? null,
                ], static fn (mixed $v): bool => is_string($v) && trim($v) !== '')));

                return [
                    'id' => (int) $row->id,
                    'reporter' => $name !== '' ? $name : ((string) ($row->email ?? 'Pelanggan')),
                    'email' => (string) ($row->email ?? ''),
                    'reason' => is_string($row->reason) && trim($row->reason) !== '' ? $row->reason : 'Tanpa keterangan alasan',
                    'created_at' => $row->created_at ? Carbon::parse($row->created_at)->translatedFormat('j M Y H:i') : '-',
                ];
            })
            ->all();

        return view('shopper.livewire.slide-overs.review-detail', [
            'reports' => $reports,
        ]);
    }
}
