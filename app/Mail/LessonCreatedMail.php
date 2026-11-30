<?php

namespace App\Mail;

use App\Models\Appointment;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class LessonCreatedMail extends Mailable
{
    use Queueable, SerializesModels;

    public $appointment;
    public $reminderText;
    public $studentName;
    public $timezone;
    public CarbonImmutable $startTime;

    public function __construct(Appointment $appointment, $studentName, $reminderText, string $timezone, CarbonImmutable $startTime)
    {
        $this->appointment = $appointment;
        $this->studentName = $studentName;
        $this->reminderText = $reminderText;
        $this->timezone = $timezone;
        $this->startTime = $startTime;
    }

    public function build()
    {
        return $this->subject('Class Scheduled Successfully')
            ->view('emails.lesson-created');
    }
}
