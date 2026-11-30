<?php

namespace Tests\Feature;

use App\Mail\LessonAppointmentReminderMail;
use App\Mail\LessonCreatedMail;
use App\Models\Appointment;
use App\Models\Student;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LessonScheduleTimezoneTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        \DB::purge('sqlite');

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->string('role');
            $table->boolean('is_active')->default(true);
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });
        Schema::create('students', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('timezone')->nullable();
            $table->string('parent_name')->nullable();
            $table->string('parent_email')->nullable();
            $table->boolean('send_notifications_to_parent')->default(false);
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });
        Schema::create('appointment_settings', function (Blueprint $table) {
            $table->id();
            $table->integer('first_reminder_minutes_before')->default(1440);
            $table->integer('second_reminder_minutes_before')->default(30);
            $table->timestamps();
        });
        Schema::create('appointments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('admin_id');
            $table->unsignedBigInteger('student_id');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('status');
            $table->text('note')->nullable();
            $table->timestamp('reminder_24h_sent_at')->nullable();
            $table->timestamp('reminder_30m_sent_at')->nullable();
            $table->timestamps();
        });
    }

    private function users(?string $timezone = 'America/New_York'): array
    {
        $admin = User::create(['name' => 'Teacher', 'email' => 'teacher@example.test', 'password' => 'password', 'role' => 'admin']);
        $student = User::create(['name' => 'Student', 'email' => 'student@example.test', 'password' => 'password', 'role' => 'student']);
        Student::create(['user_id' => $student->id, 'timezone' => $timezone]);

        return [$admin, $student];
    }

    public function test_calendar_displays_existing_skopje_times_in_the_viewers_timezone(): void
    {
        [$admin, $student] = $this->users();
        Appointment::create(['admin_id' => $admin->id, 'student_id' => $student->id, 'starts_at' => '2026-07-01 18:00:00', 'ends_at' => '2026-07-01 19:00:00', 'status' => 'scheduled']);

        $this->actingAs($admin)->getJson('/lesson-schedule/events')
            ->assertJsonPath('0.start', '2026-07-01T18:00:00+02:00');
        $this->actingAs($student)->getJson('/lesson-schedule/events')
            ->assertJsonPath('0.start', '2026-07-01T12:00:00-04:00');
        Appointment::create(['admin_id' => $admin->id, 'student_id' => $student->id, 'starts_at' => '2026-01-01 18:00:00', 'ends_at' => '2026-01-01 19:00:00', 'status' => 'scheduled']);
        $this->actingAs($student)->getJson('/lesson-schedule/events')
            ->assertJsonPath('0.start', '2026-01-01T12:00:00-05:00');
    }

    public function test_scheduling_requires_student_timezone_and_rejects_clock_change_times(): void
    {
        Mail::fake();
        [$admin, $student] = $this->users(null);
        $payload = ['student_id' => $student->id, 'starts_at' => '2026-07-01T18:00', 'duration_minutes' => 60];

        $this->actingAs($admin)->post('/lesson-schedule/events', $payload)->assertSessionHasErrors('student_id');
        $student->student->update(['timezone' => 'America/New_York']);
        $payload['starts_at'] = '2026-10-25T02:30';
        $this->actingAs($admin)->post('/lesson-schedule/events', $payload)->assertSessionHasErrors('starts_at');
        $payload['starts_at'] = '2026-03-29T02:30';
        $this->actingAs($admin)->post('/lesson-schedule/events', $payload)->assertSessionHasErrors('starts_at');
        $this->assertSame(0, Appointment::count());
    }

    public function test_student_without_timezone_cannot_view_calendar(): void
    {
        $this->withoutVite();
        [, $student] = $this->users(null);
        $this->actingAs($student)->get('/lesson-schedule')->assertOk()
            ->assertSee('set your timezone');
        $this->actingAs($student)->getJson('/lesson-schedule/events')->assertStatus(422);
    }

    public function test_rescheduling_uses_skopje_time_and_rejects_ambiguous_time(): void
    {
        [$admin, $student] = $this->users();
        $appointment = Appointment::create(['admin_id' => $admin->id, 'student_id' => $student->id, 'starts_at' => '2026-07-01 18:00:00', 'ends_at' => '2026-07-01 19:00:00', 'status' => 'scheduled']);

        $this->actingAs($admin)->patchJson("/lesson-schedule/events/{$appointment->id}", [
            'starts_at' => '2026-10-25T02:30:00',
            'ends_at' => '2026-10-25T03:30:00',
        ])->assertUnprocessable()->assertJsonValidationErrors('starts_at');
        $this->actingAs($admin)->patchJson("/lesson-schedule/events/{$appointment->id}", [
            'starts_at' => '2026-01-01T18:00:00',
            'ends_at' => '2026-01-01T19:00:00',
        ])->assertOk();
        $this->assertSame('2026-01-01 18:00:00', $appointment->fresh()->getRawOriginal('starts_at'));
    }

    public function test_scheduling_preserves_skopje_wall_time_and_emails_student_time(): void
    {
        Mail::fake();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-06-01 12:00:00', 'UTC'));
        try {
            [$admin, $student] = $this->users();
            $this->actingAs($admin)->post('/lesson-schedule/events', [
                'student_id' => $student->id,
                'starts_at' => '2026-07-01T18:00',
                'duration_minutes' => 60,
            ])->assertRedirect('/lesson-schedule');

            $this->assertSame('2026-07-01 18:00:00', Appointment::first()->getRawOriginal('starts_at'));
            Mail::assertSent(LessonCreatedMail::class, fn ($mail) => $mail->timezone === 'America/New_York'
                && $mail->startTime->setTimezone($mail->timezone)->format('H:i') === '12:00'
                && str_contains($mail->reminderText, 'reminders'));
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_weekly_repeat_creates_a_lesson_for_each_week_until_the_end_date(): void
    {
        Mail::fake();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-06-01 12:00:00', 'UTC'));
        try {
            [$admin, $student] = $this->users();
            $this->actingAs($admin)->post('/lesson-schedule/events', [
                'student_id' => $student->id,
                'starts_at' => '2026-07-06T18:00',
                'duration_minutes' => 60,
                'repeat' => 'weekly',
                'repeat_until' => '2026-07-27',
            ])->assertRedirect('/lesson-schedule')
                ->assertSessionHas('success', '4 classes have been scheduled (every Monday until 27.07.2026).');

            $this->assertSame(
                ['2026-07-06 18:00:00', '2026-07-13 18:00:00', '2026-07-20 18:00:00', '2026-07-27 18:00:00'],
                Appointment::orderBy('starts_at')->get()->map(fn ($a) => $a->getRawOriginal('starts_at'))->all()
            );
            Mail::assertSent(LessonCreatedMail::class, 1);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_weekly_repeat_skips_skopje_clock_change_weeks_and_requires_until_date(): void
    {
        Mail::fake();
        [$admin, $student] = $this->users();

        $this->actingAs($admin)->post('/lesson-schedule/events', [
            'student_id' => $student->id,
            'starts_at' => '2026-07-06T18:00',
            'duration_minutes' => 60,
            'repeat' => 'weekly',
        ])->assertSessionHasErrors('repeat_until');
        $this->assertSame(0, Appointment::count());

        // 2026-10-25 02:30 occurs twice in Skopje; that week is skipped.
        $this->actingAs($admin)->post('/lesson-schedule/events', [
            'student_id' => $student->id,
            'starts_at' => '2026-10-11T02:30',
            'duration_minutes' => 60,
            'repeat' => 'weekly',
            'repeat_until' => '2026-11-01',
        ])->assertRedirect('/lesson-schedule');

        $this->assertSame(
            ['2026-10-11 02:30:00', '2026-10-18 02:30:00', '2026-11-01 02:30:00'],
            Appointment::orderBy('starts_at')->get()->map(fn ($a) => $a->getRawOriginal('starts_at'))->all()
        );
        $this->assertStringContainsString('Skipped because of a Skopje clock change: 25.10.2026.', session('success'));
    }

    public function test_scheduling_succeeds_even_if_the_confirmation_email_fails(): void
    {
        [$admin, $student] = $this->users();
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('SMTP down'));

        $this->actingAs($admin)->post('/lesson-schedule/events', [
            'student_id' => $student->id,
            'starts_at' => '2026-07-06T18:00',
            'duration_minutes' => 60,
        ])->assertRedirect('/lesson-schedule');

        $this->assertSame(1, Appointment::count());
        $this->assertStringContainsString('confirmation email could not be sent', session('success'));
    }

    public function test_month_repeat_fills_the_remaining_weeks_of_the_month(): void
    {
        Mail::fake();
        [$admin, $student] = $this->users();
        $this->actingAs($admin)->post('/lesson-schedule/events', [
            'student_id' => $student->id,
            'starts_at' => '2026-07-06T18:00',
            'duration_minutes' => 60,
            'repeat' => 'month',
        ])->assertRedirect('/lesson-schedule')
            ->assertSessionHas('success', '4 classes have been scheduled (every Monday until the end of July 2026).');

        $this->assertSame(4, Appointment::count());
    }

    public function test_reminders_use_each_recipients_timezone(): void
    {
        Mail::fake();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-01 15:30:00', 'UTC'));
        try {
            [$admin, $student] = $this->users();
            Appointment::create(['admin_id' => $admin->id, 'student_id' => $student->id, 'starts_at' => '2026-07-01 18:00:00', 'ends_at' => '2026-07-01 19:00:00', 'status' => 'scheduled']);
            $this->assertSame(0, Artisan::call('appointments:send-reminders'));

            Mail::assertSent(LessonAppointmentReminderMail::class, fn ($mail) => $mail->hasTo('student@example.test')
                && $mail->timezone === 'America/New_York'
                && $mail->startTime->setTimezone($mail->timezone)->format('H:i') === '12:00');
            Mail::assertSent(LessonAppointmentReminderMail::class, fn ($mail) => $mail->hasTo('teacher@example.test')
                && $mail->timezone === 'Europe/Skopje'
                && $mail->startTime->setTimezone($mail->timezone)->format('H:i') === '18:00');
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_reminders_cross_skopje_spring_clock_change(): void
    {
        Mail::fake();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-03-29 00:40:00', 'UTC'));
        try {
            [$admin, $student] = $this->users();
            Appointment::create(['admin_id' => $admin->id, 'student_id' => $student->id, 'starts_at' => '2026-03-29 03:10:00', 'ends_at' => '2026-03-29 04:10:00', 'status' => 'scheduled']);

            $this->assertSame(0, Artisan::call('appointments:send-reminders'));
            Mail::assertSent(LessonAppointmentReminderMail::class, 2);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }
}
