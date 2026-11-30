<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class WfhReminderNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  string|null  $reportDate  The date the reminder is about
     *                                   (dd-mm-yyyy). The endpoint passes the
     *                                   board date; the cron omits it and the
     *                                   mail falls back to $currentDate. The
     *                                   body never claims an attendance
     *                                   status — compliance is the report.
     */
    public function __construct(
        private string $currentTime,
        private string $currentDate,
        private ?string $reportDate = null,
    ) {}

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Pengingat WFH — Anda belum melaporkan kegiatan')
            ->view('emails.wfh-reminder', [
                'nama' => $notifiable->name ?? 'Pengguna',
                'jam' => $this->currentTime,
                'tanggal' => $this->reportDate ?? $this->currentDate,
            ]);
    }

    public function toArray($notifiable): array
    {
        return [
            'user_id' => $notifiable->id,
            'date' => $this->reportDate ?? $this->currentDate,
        ];
    }
}
