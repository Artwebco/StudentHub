<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Models\AppointmentSetting;
use App\Models\User;
use App\Support\SchoolTime;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;

class LessonScheduleController extends Controller
{
    public function index(Request $request): View
    {
        $students = collect();
        $reminderSettings = null;
        $timezone = SchoolTime::TIMEZONE;

        if ($request->user()->role === 'admin') {
            $students = User::query()
                ->where('role', 'student')
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name', 'email']);

            $reminderSettings = AppointmentSetting::query()->firstOrCreate(
                [],
                [
                    'first_reminder_minutes_before' => 1440,
                    'second_reminder_minutes_before' => 30,
                ]
            );
        } else {
            $timezone = $request->user()->student?->timezone;
            if (!SchoolTime::validTimezone($timezone)) {
                $timezone = null;
            }
        }

        return view('lesson-schedule', [
            'students' => $students,
            'reminderSettings' => $reminderSettings,
            'calendarTimezone' => $timezone,
        ]);
    }

    public function events(Request $request): JsonResponse
    {
        $user = $request->user();
        $timezone = $user->role === 'admin' ? SchoolTime::TIMEZONE : $user->student?->timezone;
        if (!SchoolTime::validTimezone($timezone)) {
            abort(422, 'Please ask the school to set your timezone before viewing the lesson calendar.');
        }

        $appointments = Appointment::query()
            ->with(['student:id,name', 'admin:id,name'])
            ->where('status', 'scheduled')
            ->when($user->role !== 'admin', function ($query) use ($user) {
                $query->where('student_id', $user->id);
            })
            ->orderBy('starts_at')
            ->get();

        $events = $appointments->map(function (Appointment $appointment) use ($user, $timezone) {
            try {
                $startsAt = $this->appointmentTime($appointment, 'starts_at');
                $endsAt = $this->appointmentTime($appointment, 'ends_at');
            } catch (InvalidArgumentException $exception) {
                // Skip appointments with an ambiguous/invalid Skopje time instead of
                // failing the whole calendar feed.
                return null;
            }

            $title = $user->role === 'admin'
                ? ($appointment->student?->name ?? 'Student')
                : 'Class with ' . ($appointment->admin?->name ?? 'Admin');

            return [
                'id' => $appointment->id,
                'title' => $title,
                'start' => $startsAt->setTimezone($timezone)->format('Y-m-d\\TH:i:sP'),
                'end' => $endsAt->setTimezone($timezone)->format('Y-m-d\\TH:i:sP'),
                'extendedProps' => [
                    'note' => $appointment->note,
                    'student_name' => $appointment->student?->name,
                    'admin_name' => $appointment->admin?->name,
                ],
            ];
        })->filter()->values();

        return response()->json($events);
    }

    public function store(Request $request): RedirectResponse
    {
        if ($request->user()->role !== 'admin') {
            abort(403);
        }

        $validated = $request->validate([
            'student_id' => [
                'required',
                Rule::exists('users', 'id')->where(fn($query) => $query->where('role', 'student')),
            ],
            'starts_at' => ['required', 'date_format:Y-m-d\\TH:i'],
            'duration_minutes' => ['required', 'integer', 'min:15', 'max:240'],
            'note' => ['nullable', 'string', 'max:1000'],
            'repeat' => ['nullable', Rule::in(['none', 'weekly', 'month'])],
            'repeat_until' => ['nullable', 'date_format:Y-m-d', 'required_if:repeat,weekly'],
        ]);

        $student = User::with('student')->findOrFail($validated['student_id']);
        $timezone = $student->student?->timezone;
        if (!SchoolTime::validTimezone($timezone)) {
            throw ValidationException::withMessages([
                'student_id' => 'Set a valid timezone for this student before scheduling a lesson.',
            ]);
        }

        $duration = (int) $validated['duration_minutes'];
        $startsAt = $this->parseInput($validated['starts_at'], 'starts_at');
        $endsAt = $startsAt->utc()->addMinutes($duration)->setTimezone(SchoolTime::TIMEZONE);
        $this->parseInput($endsAt->format('Y-m-d H:i:s'), 'starts_at');

        // Build the list of start times: the first lesson plus optional weekly repeats.
        $occurrenceStarts = [$startsAt];
        $skippedDates = [];
        $repeatChoice = $validated['repeat'] ?? 'none';
        $repeatWeekly = in_array($repeatChoice, ['weekly', 'month'], true);

        if ($repeatWeekly) {
            [$firstDatePart, $timePart] = explode('T', $validated['starts_at']);
            $firstDate = CarbonImmutable::createFromFormat('!Y-m-d', $firstDatePart, 'UTC');

            if ($repeatChoice === 'month') {
                // Repeat on the same weekday and time for the rest of the month.
                $untilDate = $firstDate->endOfMonth();
            } else {
                $untilDate = CarbonImmutable::createFromFormat('!Y-m-d', $validated['repeat_until'], 'UTC');

                if ($untilDate->lessThan($firstDate)) {
                    throw ValidationException::withMessages([
                        'repeat_until' => 'The "repeat until" date must be on or after the first lesson date.',
                    ]);
                }
                if ($untilDate->greaterThan($firstDate->addMonths(12))) {
                    throw ValidationException::withMessages([
                        'repeat_until' => 'Weekly lessons can be scheduled at most 12 months ahead.',
                    ]);
                }
            }

            for ($date = $firstDate->addDays(7); $date->lessThanOrEqualTo($untilDate); $date = $date->addDays(7)) {
                try {
                    $occurrenceStart = SchoolTime::parse($date->format('Y-m-d') . ' ' . $timePart . ':00');
                    $occurrenceEnd = $occurrenceStart->utc()->addMinutes($duration)->setTimezone(SchoolTime::TIMEZONE);
                    SchoolTime::parse($occurrenceEnd->format('Y-m-d H:i:s'));
                    $occurrenceStarts[] = $occurrenceStart;
                } catch (InvalidArgumentException $exception) {
                    // Skopje clock change makes this time invalid or ambiguous; skip this week.
                    $skippedDates[] = $date->format('d.m.Y');
                }
            }
        }

        $appointment = null;
        foreach ($occurrenceStarts as $occurrenceStart) {
            $occurrenceEnd = $occurrenceStart->utc()->addMinutes($duration)->setTimezone(SchoolTime::TIMEZONE);
            $created = Appointment::create([
                'admin_id' => $request->user()->id,
                'student_id' => $validated['student_id'],
                'starts_at' => $occurrenceStart->format('Y-m-d H:i:s'),
                'ends_at' => $occurrenceEnd->format('Y-m-d H:i:s'),
                'status' => 'scheduled',
                'note' => $validated['note'] ?? null,
            ]);
            $appointment ??= $created;
        }

        // Get student and resolve recipient based on student notification preference.
        $studentProfile = $student?->student;
        $studentName = $student?->name ?? 'Student';
        $recipientEmail = $student?->email;

        if ($studentProfile?->send_notifications_to_parent && filled($studentProfile->parent_email)) {
            $recipientEmail = $studentProfile->parent_email;
        }

        $settings = AppointmentSetting::query()->first();
        $firstReminderMinutes = $settings?->first_reminder_minutes_before ?? 1440;
        $secondReminderMinutes = $settings?->second_reminder_minutes_before ?? 30;
        $diffMinutes = CarbonImmutable::now('UTC')->diffInMinutes($startsAt);
        if ($diffMinutes >= $firstReminderMinutes) {
            $reminderText = "You will receive reminders approximately {$firstReminderMinutes} and {$secondReminderMinutes} minutes before the class starts.";
        } elseif ($diffMinutes >= $secondReminderMinutes) {
            $reminderText = "You will receive a reminder approximately {$secondReminderMinutes} minutes before the class starts.";
        } else {
            $reminderText = "Your class is starting soon!";
        }

        $emailFailed = false;
        if ($recipientEmail) {
            try {
                \Mail::to($recipientEmail)->send(new \App\Mail\LessonCreatedMail($appointment, $studentName, $reminderText, $timezone, $startsAt));
            } catch (\Throwable $exception) {
                \Log::warning('Lesson confirmation email could not be sent: ' . $exception->getMessage());
                $emailFailed = true;
            }
        }

        $message = 'Class has been scheduled successfully.';
        if ($repeatWeekly) {
            $count = count($occurrenceStarts);
            $untilText = $repeatChoice === 'month'
                ? 'the end of ' . $startsAt->format('F Y')
                : CarbonImmutable::createFromFormat('!Y-m-d', $validated['repeat_until'], 'UTC')->format('d.m.Y');
            $message = "{$count} classes have been scheduled (every {$startsAt->format('l')} until {$untilText}).";
            if ($skippedDates !== []) {
                $message .= ' Skipped because of a Skopje clock change: ' . implode(', ', $skippedDates) . '.';
            }
        }

        if ($emailFailed) {
            $message .= ' Note: the confirmation email could not be sent (email server problem).';
        }

        return redirect()
            ->route('lesson-schedule')
            ->with('success', $message);
    }

    public function update(Request $request, Appointment $appointment): JsonResponse
    {
        if ($request->user()->role !== 'admin') {
            abort(403);
        }

        if ($appointment->status !== 'scheduled') {
            return response()->json([
                'message' => 'Only scheduled classes can be updated.',
            ], 422);
        }

        $validated = $request->validate([
            'starts_at' => ['required', 'date_format:Y-m-d\\TH:i:s'],
            'ends_at' => ['required', 'date_format:Y-m-d\\TH:i:s'],
        ]);

        $startsAt = $this->parseInput($validated['starts_at'], 'starts_at');
        $endsAt = $this->parseInput($validated['ends_at'], 'ends_at');
        if ($endsAt->lessThanOrEqualTo($startsAt)) {
            throw ValidationException::withMessages(['ends_at' => 'The end time must be after the start time.']);
        }

        $appointment->update([
            'starts_at' => $startsAt->format('Y-m-d H:i:s'),
            'ends_at' => $endsAt->format('Y-m-d H:i:s'),
            'reminder_24h_sent_at' => null,
            'reminder_30m_sent_at' => null,
        ]);

        return response()->json([
            'message' => 'Class was rescheduled successfully.',
        ]);
    }

    public function destroy(Request $request, Appointment $appointment): JsonResponse
    {
        if ($request->user()->role !== 'admin') {
            abort(403);
        }

        if ($appointment->status !== 'scheduled') {
            return response()->json([
                'message' => 'Only scheduled classes can be cancelled.',
            ], 422);
        }

        $appointment->update([
            'status' => 'cancelled',
        ]);

        return response()->json([
            'message' => 'Class was cancelled successfully.',
        ]);
    }

    public function updateReminderSettings(Request $request): RedirectResponse
    {
        if ($request->user()->role !== 'admin') {
            abort(403);
        }

        $validated = $request->validate([
            'first_reminder_minutes_before' => ['required', 'integer', 'min:10', 'max:10080'],
            'second_reminder_minutes_before' => ['required', 'integer', 'min:5', 'lt:first_reminder_minutes_before'],
        ]);

        $settings = AppointmentSetting::query()->firstOrCreate(
            [],
            [
                'first_reminder_minutes_before' => 1440,
                'second_reminder_minutes_before' => 30,
            ]
        );

        $settings->update($validated);

        return redirect()
            ->route('lesson-schedule')
            ->with('success', 'Reminder settings updated successfully.');
    }

    private function parseInput(string $value, string $field): CarbonImmutable
    {
        try {
            return SchoolTime::parse($value);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([$field => $exception->getMessage()]);
        }
    }

    private function appointmentTime(Appointment $appointment, string $field): CarbonImmutable
    {
        try {
            return SchoolTime::parse($appointment->getRawOriginal($field));
        } catch (InvalidArgumentException $exception) {
            abort(422, "Appointment #{$appointment->id} has an ambiguous or invalid Skopje time. Please contact the school.");
        }
    }
}
