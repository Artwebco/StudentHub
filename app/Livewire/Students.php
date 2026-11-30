<?php

namespace App\Livewire;

use Livewire\Component;
use App\Models\Student;
use App\Models\User;
use App\Notifications\StudentWelcomeNotification;
use Livewire\WithPagination;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;

class Students extends Component
{
    use WithPagination;

    public $first_name, $last_name, $first_name_mk, $last_name_mk;
    public $email, $phone, $country, $timezone = '';
    public $parent_name = '', $parent_email = '';
    public $send_invoices_to_parent = false, $send_notifications_to_parent = false;
    public $password = null;
    public $active = true, $invoice_type = 'individual', $hourly_rate = 0;
    public $studentId;
    public $isOpen = false;
    public $showArchived = false;

    // Својства за пребарување и сортирање
    public $search = '';
    public $sortField = 'created_at';
    public $sortDirection = 'desc';

    // Ресетирај пагинација кога корисникот пребарува
    public function updatingSearch()
    {
        $this->resetPage();
    }

    public function updatedSendInvoicesToParent($value)
    {
        $this->validateParentEmailRequirement((bool) $value || (bool) $this->send_notifications_to_parent);
    }

    public function updatedSendNotificationsToParent($value)
    {
        $this->validateParentEmailRequirement((bool) $value || (bool) $this->send_invoices_to_parent);
    }

    public function updatedParentEmail()
    {
        if ($this->send_invoices_to_parent || $this->send_notifications_to_parent) {
            $this->validateOnly('parent_email', ['parent_email' => 'required|email']);
        }
    }

    private function validateParentEmailRequirement(bool $mustBePresent): void
    {
        if ($mustBePresent) {
            $this->validateOnly('parent_email', ['parent_email' => 'required|email']);
            return;
        }

        $this->resetValidation('parent_email');
    }

    public function sortBy($field)
    {
        if ($this->sortField === $field) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortField = $field;
            $this->sortDirection = 'desc';
        }
    }

    public function render()
    {
        $query = Student::with('user')
            ->withCount('lessons')
            ->withSum('lessons', 'price_at_time')
            ->withSum('invoices', 'total_amount');

        // Филтер за архива (Soft Delete)
        if ($this->showArchived) {
            $query->onlyTrashed();
        }

        // Логика за пребарување (Име, Презиме, Емаил, Телефон, Држава)
        if (!empty($this->search)) {
            $query->where(function ($q) {
                $q->where('first_name', 'like', '%' . $this->search . '%')
                    ->orWhere('last_name', 'like', '%' . $this->search . '%')
                    ->orWhere('email', 'like', '%' . $this->search . '%')
                    ->orWhere('phone', 'like', '%' . $this->search . '%')
                    ->orWhere('country', 'like', '%' . $this->search . '%');
            });
        }

        // Динамично сортирање
        $query->orderBy($this->sortField, $this->sortDirection);

        return view('livewire.students-registration', [
            'students' => $query->paginate(10),
            'lessonTemplates' => \App\Models\LessonTemplate::all()
        ])->layout('layouts.app');
    }

    public function restore($id)
    {
        $student = Student::withTrashed()->findOrFail($id);
        if ($student->user()->withTrashed()->exists()) {
            $student->user()->withTrashed()->restore();
        }
        $student->restore();
        session()->flash('message', __('admin.students.restored'));
    }

    public function toggleActive($id)
    {
        $student = Student::withTrashed()->findOrFail($id);
        $newStatus = $student->active ? 0 : 1;

        $student->active = $newStatus;
        $student->save();

        if ($student->user) {
            $user = $student->user;
            $user->is_active = $newStatus;
            $user->save();
        }

        session()->flash('message', __('admin.students.status_updated'));
    }

    public function create()
    {
        $this->resetInputFields();
        $this->openModal();
    }

    public function openModal()
    {
        $this->isOpen = true;
    }

    public function closeModal()
    {
        $this->isOpen = false;
    }

    private function resetInputFields()
    {
        $this->studentId = null;
        $this->first_name = '';
        $this->last_name = '';
        $this->first_name_mk = '';
        $this->last_name_mk = '';
        $this->email = '';
        $this->phone = '';
        $this->country = '';
        $this->timezone = '';
        $this->parent_name = '';
        $this->parent_email = '';
        $this->send_invoices_to_parent = false;
        $this->send_notifications_to_parent = false;
        $this->active = true;
        $this->invoice_type = 'individual';
        $this->hourly_rate = 0;
        $this->search = '';
    }

    public function store()
    {
        $rules = [
            'first_name' => 'required',
            'last_name' => 'required',
            'first_name_mk' => 'required',
            'last_name_mk' => 'required',
            'email' => 'required|email',
            'timezone' => 'required|timezone',
            'parent_name' => 'nullable|string|max:255',
            'parent_email' => 'nullable|email',
            'send_invoices_to_parent' => 'boolean',
            'send_notifications_to_parent' => 'boolean',
        ];
        if ($this->studentId) {
            $student = Student::find($this->studentId);
            $userId = $student ? $student->user_id : null;
            $rules['email'] .= '|unique:users,email,' . $userId;
        } else {
            $rules['email'] .= '|unique:users,email';
        }

        if ($this->send_invoices_to_parent || $this->send_notifications_to_parent) {
            $rules['parent_email'] = 'required|email';
        }

        $this->validate($rules);

        if ($this->studentId) {
            $student = Student::find($this->studentId);
            $student->update([
                'first_name' => $this->first_name,
                'last_name' => $this->last_name,
                'first_name_mk' => $this->first_name_mk,
                'last_name_mk' => $this->last_name_mk,
                'email' => $this->email,
                'phone' => $this->phone,
                'country' => $this->country,
                'timezone' => $this->timezone,
                'parent_name' => $this->parent_name,
                'parent_email' => $this->parent_email,
                'send_invoices_to_parent' => (bool) $this->send_invoices_to_parent,
                'send_notifications_to_parent' => (bool) $this->send_notifications_to_parent,
                'active' => $this->active,
                'invoice_type' => $this->invoice_type,
            ]);

            if ($student->user) {
                $student->user->update([
                    'name' => $this->first_name . ' ' . $this->last_name,
                    'email' => $this->email,
                ]);
            }
        } else {
            $user = DB::transaction(function () {
                $user = User::create([
                    'name' => $this->first_name . ' ' . $this->last_name,
                    'email' => $this->email,
                    'password' => Hash::make(bin2hex(random_bytes(8))),
                    'role' => 'student',
                ]);

                Student::create([
                    'user_id' => $user->id,
                    'first_name' => $this->first_name,
                    'last_name' => $this->last_name,
                    'first_name_mk' => $this->first_name_mk,
                    'last_name_mk' => $this->last_name_mk,
                    'email' => $this->email,
                    'phone' => $this->phone,
                    'country' => $this->country,
                    'timezone' => $this->timezone,
                    'parent_name' => $this->parent_name,
                    'parent_email' => $this->parent_email,
                    'send_invoices_to_parent' => (bool) $this->send_invoices_to_parent,
                    'send_notifications_to_parent' => (bool) $this->send_notifications_to_parent,
                    'active' => $this->active,
                    'invoice_type' => $this->invoice_type,
                ]);

                return $user;
            });

            Password::sendResetLink(['email' => $user->email], function ($resetUser, $token) {
                $resetUrl = url(route('password.reset', [
                    'token' => $token,
                    'email' => $resetUser->getEmailForPasswordReset(),
                ], false));

                $resetUser->notify(new StudentWelcomeNotification($resetUrl));
            });
        }
        $isUpdate = (bool) $this->studentId;
        $this->resetInputFields();
        $this->closeModal();
        session()->flash('message', __($isUpdate ? 'admin.students.updated' : 'admin.students.created'));
    }

    public function edit($id)
    {
        $student = Student::findOrFail($id);
        $this->studentId = $student->id;
        $this->first_name = $student->first_name;
        $this->last_name = $student->last_name;
        $this->first_name_mk = $student->first_name_mk;
        $this->last_name_mk = $student->last_name_mk;
        $this->email = $student->email;
        $this->phone = $student->phone;
        $this->country = $student->country;
        $this->timezone = $student->timezone ?? '';
        $this->parent_name = $student->parent_name ?? '';
        $this->parent_email = $student->parent_email ?? '';
        $this->send_invoices_to_parent = (bool) ($student->send_invoices_to_parent ?? false);
        $this->send_notifications_to_parent = (bool) ($student->send_notifications_to_parent ?? false);
        $this->active = $student->active;
        $this->invoice_type = $student->invoice_type;
        $this->openModal();
    }

    public function delete($id)
    {
        $student = Student::findOrFail($id);
        if ($student->user) {
            $student->user->delete();
        }
        $student->delete();
        session()->flash('message', __('admin.students.archived'));
    }

    public function forceDeleteStudent($id)
    {
        $student = Student::withTrashed()->findOrFail($id);

        if (!$student->trashed()) {
            session()->flash('error', __('admin.students.force_delete_only_archived'));
            return;
        }

        DB::transaction(function () use ($student) {
            // Hard-delete lessons first — lessons.student_id has RESTRICT (no cascade)
            $student->lessons()->delete();

            $userId = $student->user_id;

            if ($userId) {
                // Delete the user; DB cascades handle the rest:
                //   students      (students.user_id → users, onDelete cascade)
                //   invoices      (invoices.student_id → students, onDelete cascade)
                //   lesson_logs   (lesson_logs.student_id → students, onDelete cascade)
                //   student_lesson_prices (student_lesson_prices.student_id → students, onDelete cascade)
                //   appointments  (appointments.student_id → users, onDelete cascade)
                $user = User::withTrashed()->findOrFail($userId);
                $user->forceDelete();
            } else {
                // No linked user — clean up manually and delete student
                $student->invoices()->delete();
                $student->forceDelete();
            }
        });

        session()->flash('message', __('admin.students.force_deleted'));
    }
}
