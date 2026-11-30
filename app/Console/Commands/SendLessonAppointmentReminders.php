<?php

namespace App\Console\Commands;

use App\Mail\LessonAppointmentReminderMail;
use App\Models\Appointment;
use App\Models\AppointmentSetting;
use App\Support\SchoolTime;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;

class SendLessonAppointmentReminders extends Command
{
    protected $signature = 'appointments:send-reminders';

    protected $description = 'Send 24-hour and 30-minute reminder emails for scheduled lessons';

    public function handle(): int
    {
        $settings = AppointmentSetting::query()->first();
        $firstReminderMinutes = (int) ($settings?->first_reminder_minutes_before ?? 1440);
        $secondReminderMinutes = (int) ($settings?->second_reminder_minutes_before ?? 30);

        if ($secondReminderMinutes >= $firstReminderMinutes) {
            $secondReminderMinutes = max(5, $firstReminderMinutes - 5);
        }

        $firstSucceeded = $this->sendRemindersForWindow(
            column: 'reminder_24h_sent_at',
            fromMinutes: max(0, $firstReminderMinutes - 5),
            toMinutes: $firstReminderMinutes + 5,
            label: $this->formatReminderLabel($firstReminderMinutes)
        );

        $secondSucceeded = $this->sendRemindersForWindow(
            column: 'reminder_30m_sent_at',
            fromMinutes: max(0, $secondReminderMinutes - 5),
            toMinutes: $secondReminderMinutes + 5,
            label: $this->formatReminderLabel($secondReminderMinutes)
        );

        return $firstSucceeded && $secondSucceeded ? self::SUCCESS : self::FAILURE;
    }

    private function sendRemindersForWindow(string $column, int $fromMinutes, int $toMinutes, string $label): bool
    {
        $now = CarbonImmutable::now('UTC');
        $windowStart = $now->addMinutes($fromMinutes);
        $windowEnd = $now->addMinutes($toMinutes);
        $queryStart = $windowStart->subDay()->setTimezone(SchoolTime::TIMEZONE)->format('Y-m-d H:i:s');
        $queryEnd = $windowEnd->addDay()->setTimezone(SchoolTime::TIMEZONE)->format('Y-m-d H:i:s');
        $succeeded = true;

        $appointments = Appointment::query()
            ->with(['student:id,name,email', 'student.student:id,user_id,timezone,parent_name,parent_email,send_notifications_to_parent', 'admin:id,name,email'])
            ->where('status', 'scheduled')
            ->whereNull($column)
            ->whereBetween('starts_at', [$queryStart, $queryEnd])
            ->get();

        foreach ($appointments as $appointment) {
            if (!$appointment instanceof Appointment) {
                continue;
            }

            try {
                $startsAt = SchoolTime::parse($appointment->getRawOriginal('starts_at'));
                $endsAt = SchoolTime::parse($appointment->getRawOriginal('ends_at'));
            } catch (InvalidArgumentException $exception) {
                $this->error("Appointment #{$appointment->id} has an ambiguous or invalid Skopje time and needs review.");
                $succeeded = false;
                continue;
            }

            if ($startsAt->lessThan($windowStart) || $startsAt->greaterThan($windowEnd)) {
                continue;
            }

            $studentProfile = $appointment->student?->student;
            $studentTimezone = $studentProfile?->timezone;
            if (!SchoolTime::validTimezone($studentTimezone)) {
                $this->error("Appointment #{$appointment->id} needs a valid student timezone.");
                $succeeded = false;
                continue;
            }
            $sendToParent = (bool) ($studentProfile?->send_notifications_to_parent ?? false);
            $studentRecipientEmail = $sendToParent
                ? ($studentProfile?->parent_email ?: $appointment->student?->email)
                : $appointment->student?->email;
            $studentRecipientName = $sendToParent
                ? ($studentProfile?->parent_name ?: ($appointment->student?->name ?? 'Parent'))
                : ($appointment->student?->name ?? 'Student');

            $recipients = collect([
                [
                    'email' => $studentRecipientEmail,
                    'name' => $studentRecipientName,
                    'timezone' => $studentTimezone,
                ],
                [
                    'email' => $appointment->admin?->email,
                    'name' => $appointment->admin?->name ?? 'Admin',
                    'timezone' => SchoolTime::TIMEZONE,
                ],
            ])
                ->filter(fn(array $recipient) => filled($recipient['email']))
                ->unique('email')
                ->values();

            foreach ($recipients as $recipient) {
                $mailable = new LessonAppointmentReminderMail($appointment, $label, $recipient['name'], $recipient['timezone'], $startsAt, $endsAt);

                Mail::to($recipient['email'])->send($mailable);
            }

            $appointment->forceFill([
                $column => now(),
            ])->save();

            $this->info("Sent {$label} reminder for appointment #{$appointment->id}");
        }

        return $succeeded;
    }

    private function formatReminderLabel(int $minutes): string
    {
        if ($minutes % 60 === 0) {
            $hours = (int) ($minutes / 60);

            if ($hours > 24 && $hours % 24 === 0) {
                $days = (int) ($hours / 24);

                return $days === 1 ? '1 day' : "{$days} days";
            }

            return $hours === 1 ? '1 hour' : "{$hours} hours";
        }

        return $minutes === 1 ? '1 minute' : "{$minutes} minutes";
    }
}
