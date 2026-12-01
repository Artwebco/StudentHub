<x-app-layout>
    @php
        $oldStarts = old('starts_at');
        $oldDate = $oldStarts ? substr($oldStarts, 0, 10) : '';
        $oldTime = $oldStarts ? substr($oldStarts, 11, 5) : '09:00';
        $oldDuration = (int) old('duration_minutes', 60);
        $oldRepeat = old('repeat', 'none');

        $firstVal = (int) ($reminderSettings?->first_reminder_minutes_before ?? 1440);
        $secondVal = (int) ($reminderSettings?->second_reminder_minutes_before ?? 30);

        $reminderPresets = [
            1440 => '24 hours before lesson',
            720 => '12 hours before lesson',
            360 => '6 hours before lesson',
            120 => '2 hours before lesson',
            60 => '1 hour before lesson',
            30 => '30 minutes before lesson',
            15 => '15 minutes before lesson',
        ];

        $shortLabel = function ($m) {
            $map = [1440 => '24h', 720 => '12h', 360 => '6h', 120 => '2h', 60 => '1h', 30 => '30m', 15 => '15m'];
            if (isset($map[$m])) {
                return $map[$m];
            }
            if ($m % 60 === 0) {
                return intdiv($m, 60) . 'h';
            }

            return $m . 'm';
        };

        $firstShort = $shortLabel($firstVal);
        $secondShort = $shortLabel($secondVal);
        $reminderSummary = $firstShort . ' & ' . $secondShort;

        $firstOptions = $reminderPresets;
        if (!isset($firstOptions[$firstVal])) {
            $firstOptions[$firstVal] = $shortLabel($firstVal) . ' before lesson';
        }
        $secondOptions = $reminderPresets;
        if (!isset($secondOptions[$secondVal])) {
            $secondOptions[$secondVal] = $shortLabel($secondVal) . ' before lesson';
        }
    @endphp

    <div class="space-y-6">
        {{-- Compact header bar --}}
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 border-b border-gray-200 pb-4">
            <div>
                <div class="flex items-center gap-2.5">
                    <h2 class="text-xl font-bold text-gray-900">Lesson Schedule</h2>
                    @if ($calendarTimezone)
                        <span
                            class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-600 border border-gray-200">
                            <svg class="h-3 w-3 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M12 21a9 9 0 100-18 9 9 0 000 18zM3.6 9h16.8M3.6 15h16.8M12 3a15 15 0 010 18M12 3a15 15 0 000 18" />
                            </svg>
                            {{ $calendarTimezone }}
                        </span>
                    @endif
                </div>
                <p class="text-md text-gray-600 mt-0.5">
                    @if (auth()->user()->role === 'admin')
                        Click any date on the calendar to schedule, or use the quick actions.
                    @else
                        Read-only calendar view of your scheduled lessons.
                    @endif
                </p>
            </div>

            @if (auth()->user()->role === 'admin')
                <div class="flex items-center gap-3">
                    <button type="button" x-data="" x-on:click.prevent="$dispatch('open-modal', 'reminder-settings')"
                        class="group inline-flex h-10 items-center gap-2 px-4 py-2 rounded-lg text-sm font-medium text-slate-600 bg-white border border-slate-200 hover:bg-slate-50 shadow-xs transition">
                        <svg class="h-4 w-4 text-amber-500 group-hover:scale-110 transition-transform" fill="none"
                            stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="M15 17h5l-1.4-1.4A2 2 0 0118 14.2V11a6 6 0 00-4-5.7V5a2 2 0 10-4 0v.3A6 6 0 006 11v3.2c0 .5-.2 1-.6 1.4L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9" />
                        </svg>
                        <span>Reminders: <strong class="font-semibold text-slate-900" id="header-reminder-summary">{{ $reminderSummary }}</strong></span>
                        <svg class="h-3.5 w-3.5 text-slate-400 ml-0.5" fill="none" stroke="currentColor"
                            viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="M21 4h-7M10 4H3M21 12h-9M8 12H3M21 20h-5M12 20H3M14 2v4M8 10v4M16 18v4" />
                        </svg>
                    </button>

                    <button type="button" x-data="" x-on:click.prevent="$dispatch('open-schedule-drawer', '')"
                        class="bg-blue-600 hover:bg-blue-700 text-white font-semibold py-2 px-4 rounded-xl shadow-lg shadow-blue-200 transition-all transform hover:scale-105 active:scale-95 inline-flex items-center gap-2">
                        <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                        </svg>
                        <span>Schedule Lesson</span>
                    </button>
                </div>
            @endif
        </div>

        @if (session('success'))
            <x-flash-message :message="session('success')" />
        @endif

        <div class="bg-white border border-gray-200 rounded-2xl shadow-sm p-4 sm:p-6">
            @if ($calendarTimezone)
                <p id="calendar-error" class="hidden text-red-600" role="alert"></p>
                <div id="lesson-calendar" style="min-height: 620px;"></div>
            @else
                <p class="text-red-600" role="alert">Please ask the school to set your timezone before viewing the lesson calendar.</p>
            @endif
        </div>
    </div>

    @if (auth()->user()->role === 'admin')
        {{-- SLIDE-OVER DRAWER: Schedule New Lesson (reuses the project's right-to-left drawer pattern) --}}
        <div x-data="{
            open: false,
            selectedDate: @js($oldDate),
            selectedTime: @js($oldTime),
            selectedDuration: @js($oldDuration),
            repeat: @js($oldRepeat),
            openWith(date) {
                if (date) {
                    this.selectedDate = date;
                }
                this.open = true;
            }
        }" x-on:open-schedule-drawer.window="openWith($event.detail)"
            x-on:keydown.escape.window="open = false"
            x-init="$watch('open', value => document.body.classList.toggle('overflow-y-hidden', value))"
            x-show="open" style="display: none;" class="fixed inset-0 z-50">

            <div x-show="open" x-transition:enter="transition ease-out duration-300" x-transition:enter-start="opacity-0"
                x-transition:enter-end="opacity-100" x-transition:leave="transition ease-in duration-200"
                x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0"
                class="fixed inset-0 bg-gray-900/50 backdrop-blur-sm" @click="open = false"></div>

            <div x-show="open" x-transition:enter="transform transition ease-out duration-300"
                x-transition:enter-start="translate-x-full" x-transition:enter-end="translate-x-0"
                x-transition:leave="transform transition ease-in duration-200" x-transition:leave-start="translate-x-0"
                x-transition:leave-end="translate-x-full"
                class="fixed inset-y-0 right-0 w-full sm:max-w-xl bg-white rounded-none sm:rounded-l-3xl shadow-2xl z-50 border-l border-gray-100 flex flex-col">

                <div class="px-8 py-6 border-b border-gray-100 flex justify-between items-center">
                    <div>
                        <h3 class="text-xl font-bold text-gray-900">Schedule New Lesson</h3>
                        <p class="text-sm text-gray-500 mt-1">Timezone: {{ $calendarTimezone ?? 'Europe/Skopje' }}</p>
                    </div>
                    <button type="button" @click="open = false"
                        class="text-gray-400 hover:text-gray-600 hover:bg-gray-100 p-2 rounded-full transition text-2xl leading-none">
                        <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M18 6L6 18M6 6l12 12"></path>
                        </svg>
                    </button>
                </div>

                <form method="POST" action="{{ route('lesson-schedule.store') }}" id="lesson-form"
                    class="px-8 py-8 space-y-4 overflow-y-auto flex-1"
                    x-data="{
                        studentOpen: false,
                        search: '',
                        selectedId: @js((string) old('student_id', '')),
                        selectedName: @js(optional($students->firstWhere('id', (int) old('student_id')))->name ?? ''),
                        students: @js($students->map(fn($student) => ['id' => (string) $student->id, 'name' => $student->name])->values()),
                        filteredStudents() {
                            const term = this.search.trim().toLowerCase();
                            if (!term) return this.students;
                            return this.students.filter(student => student.name.toLowerCase().includes(term));
                        },
                        selectStudent(student) {
                            this.selectedId = student.id;
                            this.selectedName = student.name;
                            this.search = '';
                            this.studentOpen = false;
                        }
                    }" x-on:click.outside="studentOpen = false">
                    @csrf

                    <div class="relative">
                        <span class="block text-xs font-bold text-gray-500 uppercase tracking-wider mb-2">Student
                            <span class="text-red-500">*</span></span>
                        <input type="hidden" id="student_id" name="student_id" :value="selectedId">

                        <button type="button" @click="studentOpen = !studentOpen"
                            class="w-full h-11 border border-gray-200 rounded-xl shadow-sm text-sm bg-white flex items-center justify-between px-3 cursor-pointer focus:border-blue-500 focus:ring-blue-500 transition">
                            <span :class="selectedName ? 'text-gray-900' : 'text-gray-400'"
                                x-text="selectedName || 'Select a student...'"></span>
                            <svg class="h-4 w-4 text-gray-400 transition-transform" :class="studentOpen ? 'rotate-180' : ''"
                                fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M19 9l-7 7-7-7" />
                            </svg>
                        </button>

                        <div x-show="studentOpen" x-transition
                            class="absolute z-20 mt-1 w-full overflow-hidden rounded-xl border border-gray-200 bg-white shadow-2xl"
                            style="display: none;">
                            <div class="border-b bg-gray-50 p-2">
                                <div class="relative">
                                    <div class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3">
                                        <svg class="h-4 w-4 text-gray-400" fill="none" stroke="currentColor"
                                            viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                                        </svg>
                                    </div>
                                    <input type="text" x-model="search" @click.stop placeholder="Search student..."
                                        class="w-full h-11 pl-9 p-2 border border-gray-300 rounded-xl text-sm focus:ring-blue-500 focus:border-blue-500">
                                </div>
                            </div>

                            <ul class="max-h-60 overflow-y-auto py-1">
                                <template x-for="student in filteredStudents()" :key="student.id">
                                    <li>
                                        <button type="button" @click="selectStudent(student)"
                                            class="w-full px-3 py-2 text-left text-sm text-gray-700 transition hover:bg-blue-600 hover:text-white"
                                            x-text="student.name"></button>
                                    </li>
                                </template>

                                <li x-show="filteredStudents().length === 0"
                                    class="px-3 py-3 text-center text-xs italic text-gray-400">
                                    No matching students
                                </li>
                            </ul>
                        </div>

                        @error('student_id')
                            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <span class="block text-xs font-bold text-gray-500 uppercase tracking-wider mb-2">Date
                                <span class="text-red-500">*</span></span>
                            <input id="lesson_date" type="date" x-model="selectedDate" required
                                class="w-full h-11 border border-gray-200 rounded-xl shadow-sm text-sm text-gray-800 focus:border-blue-500 focus:ring-blue-500 outline-none transition">
                        </div>
                        <div>
                            <span class="block text-xs font-bold text-gray-500 uppercase tracking-wider mb-2">Start
                                Time <span class="text-red-500">*</span></span>
                            <input id="lesson_time" type="time" x-model="selectedTime" required
                                class="w-full h-11 border border-gray-200 rounded-xl shadow-sm text-sm text-gray-800 focus:border-blue-500 focus:ring-blue-500 outline-none transition">
                        </div>
                    </div>

                    <input type="hidden" name="starts_at" :value="selectedDate + 'T' + selectedTime">

                    <div>
                        <div class="flex items-center justify-between mb-2">
                            <span class="block text-xs font-bold text-gray-500 uppercase tracking-wider">Duration</span>
                            <span class="text-xs font-medium text-blue-600" x-text="selectedDuration + ' minutes'"></span>
                        </div>
                        <input type="hidden" name="duration_minutes" :value="selectedDuration">
                        <div class="flex gap-2">
                            <template x-for="mins in [30, 45, 60, 90]" :key="mins">
                                <button type="button" @click="selectedDuration = mins"
                                    :class="selectedDuration === mins
                                        ? 'flex-1 py-2 text-xs font-semibold rounded-xl border-2 border-blue-600 bg-blue-50 text-blue-700 transition'
                                        : 'flex-1 py-2 text-xs font-semibold rounded-xl border border-gray-200 text-gray-600 hover:bg-gray-50 transition'"
                                    x-text="mins + 'm'"></button>
                            </template>
                        </div>
                        @error('duration_minutes')
                            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <span class="block text-xs font-bold text-gray-500 uppercase tracking-wider mb-2">Repeat</span>
                        <select id="repeat" name="repeat" x-model="repeat"
                            class="w-full h-11 border border-gray-200 rounded-xl shadow-sm text-sm text-gray-800 focus:border-blue-500 focus:ring-blue-500 outline-none transition">
                            <option value="none">Doesn't repeat</option>
                            <option value="month">Every week until the end of this month</option>
                            <option value="weekly">Every week until a date I choose</option>
                        </select>
                        @error('repeat')
                            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                        @enderror

                        <div x-show="repeat === 'weekly'" x-transition class="mt-4">
                            <span class="block text-xs font-bold text-gray-500 uppercase tracking-wider mb-2">Until
                                (last lesson date)</span>
                            <input id="repeat_until" name="repeat_until" type="date"
                                value="{{ old('repeat_until') }}" :required="repeat === 'weekly'"
                                class="w-full h-11 border border-gray-200 rounded-xl shadow-sm text-sm text-gray-800 focus:border-blue-500 focus:ring-blue-500 outline-none transition">
                            @error('repeat_until')
                                <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>

                    <div>
                        <span class="block text-xs font-bold text-gray-500 uppercase tracking-wider mb-2">Note
                            <span class="text-gray-400 font-normal lowercase">(optional)</span></span>
                        <textarea id="note" name="note" rows="3"
                            placeholder="Add lesson topic, homework, or meeting link..."
                            class="w-full border border-gray-200 rounded-xl shadow-sm text-sm text-gray-800 p-2 placeholder:text-gray-400 focus:border-blue-500 focus:ring-blue-500 outline-none transition resize-none">{{ old('note') }}</textarea>
                        @error('note')
                            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="p-3 rounded-lg flex items-center justify-between"
                        style="background-color: rgb(255 251 235 / 0.7); border: 1px solid rgb(253 230 138 / 0.8);">
                        <div class="flex items-center gap-2.5">
                            <svg class="h-4 w-4 shrink-0" style="color: rgb(217 119 6 / 1);" fill="none" stroke="currentColor"
                                viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M15 17h5l-1.4-1.4A2 2 0 0118 14.2V11a6 6 0 00-4-5.7V5a2 2 0 10-4 0v.3A6 6 0 006 11v3.2c0 .5-.2 1-.6 1.4L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9" />
                            </svg>
                            <div class="text-sm" style="color: rgb(120 53 15 / 1);">
                                <span class="font-medium">Auto-reminders active:</span>
                                <span id="drawer-reminder-text">{{ $reminderSummary }} before</span>
                            </div>
                        </div>
                        <button type="button" x-data="" x-on:click.prevent="$dispatch('open-modal', 'reminder-settings')"
                            class="text-sm font-semibold underline px-2.5 py-1.5 -mr-1 rounded hover:bg-amber-100/60 transition"
                            style="color: rgb(180 83 9 / 1);">
                            Edit
                        </button>
                    </div>
                </form>

                <div class="px-8 py-6 border-t border-gray-100 flex justify-end gap-3">
                    <button type="button" @click="open = false"
                        class="px-6 py-3 text-gray-500 font-semibold hover:text-gray-700">
                        Cancel
                    </button>
                    <button type="submit" form="lesson-form"
                        class="bg-blue-600 hover:bg-blue-700 text-white px-8 py-2.5 rounded-xl font-bold shadow-lg shadow-blue-200 transition transform active:scale-95">
                        <span>Schedule Lesson</span>
                    </button>
                </div>
            </div>
        </div>

        {{-- CENTERED MODAL: Automated Reminders (matches the student-prices modal animation & radius) --}}
        <div x-data="{ open: false }"
            x-on:open-modal.window="$event.detail == 'reminder-settings' ? open = true : null"
            x-on:keydown.escape.window="open = false"
            :class="{ 'pointer-events-none': !open }"
            class="fixed inset-0 z-50 flex items-center justify-center p-4">

            <div x-show="open" x-transition:enter="transition ease-out duration-300" x-transition:enter-start="opacity-0"
                x-transition:enter-end="opacity-100" x-transition:leave="transition ease-in duration-300"
                x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0"
                style="display: none;"
                class="fixed inset-0 bg-gray-900/50 backdrop-blur-sm" @click="open = false"></div>

            <div x-show="open" x-transition:enter="animate-swal-show" x-transition:leave="animate-swal-hide"
                style="display: none; max-height: 85vh;"
                class="relative bg-white rounded-3xl shadow-2xl max-w-lg w-full overflow-hidden z-50 border border-gray-100 flex flex-col">
                <form method="POST" action="{{ route('lesson-schedule.reminder-settings.update') }}"
                    id="reminder-settings-form" class="flex flex-col flex-1 min-h-0"
                    x-data="{
                        firstEnabled: true,
                        secondEnabled: true,
                        firstVal: @js((string) $firstVal),
                        secondVal: @js((string) $secondVal),
                        error: '',
                        sync() {
                            this.$refs.firstHidden.value = this.firstVal;
                            this.$refs.secondHidden.value = this.secondVal;
                            const first = Number(this.firstVal);
                            const second = Number(this.secondVal);
                            if (Number.isFinite(first) && Number.isFinite(second) && second >= first) {
                                this.error = 'Second reminder must be less than the first reminder.';
                            } else {
                                this.error = '';
                            }
                        }
                    }" x-init="sync()">
                @csrf
                @method('PUT')

                <div class="px-5 sm:px-8 pt-6 sm:pt-8 pb-4 flex justify-between items-start gap-3 shrink-0">
                    <div class="flex items-center gap-2.5">
                        <div class="w-8 h-8 rounded-lg bg-amber-100 text-amber-600 flex items-center justify-center">
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M15 17h5l-1.4-1.4A2 2 0 0118 14.2V11a6 6 0 00-4-5.7V5a2 2 0 10-4 0v.3A6 6 0 006 11v3.2c0 .5-.2 1-.6 1.4L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9" />
                            </svg>
                        </div>
                        <div>
                            <h3 class="text-2xl font-bold text-gray-800">Automated Reminders</h3>
                            <p class="text-sm text-gray-500 mt-1">Applies to all scheduled lessons</p>
                        </div>
                    </div>
                    <button type="button" @click="open = false" class="text-gray-400 hover:text-gray-600 transition p-2">
                        <svg xmlns="http://www.w3.org/2000/svg" class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                        </svg>
                    </button>
                </div>

                <div class="px-5 sm:px-8 py-5 sm:py-6 space-y-4 overflow-y-auto">
                    <input type="hidden" name="first_reminder_minutes_before" x-ref="firstHidden">
                    <input type="hidden" name="second_reminder_minutes_before" x-ref="secondHidden">

                    <div class="p-4 rounded-xl border border-gray-200 bg-gray-50/50 space-y-2">
                        <div class="flex items-center justify-between">
                            <span class="block text-xs font-semibold text-gray-600">First Reminder</span>
                            <label class="relative inline-flex items-center cursor-pointer">
                                <input type="checkbox" x-model="firstEnabled" class="sr-only">
                                <span class="block rounded-full"
                                    :style="firstEnabled
                                        ? 'width:36px;height:20px;background-color:#2563eb;transition:background-color .2s'
                                        : 'width:36px;height:20px;background-color:#cbd5e1;transition:background-color .2s'">
                                    <span class="block rounded-full bg-white"
                                        :style="(firstEnabled ? 'transform:translateX(16px)' : 'transform:translateX(0)') + ';position:absolute;top:2px;left:2px;width:16px;height:16px;box-shadow:0 1px 2px rgba(0,0,0,.2);transition:transform .2s'"></span>
                                </span>
                            </label>
                        </div>
                        <select x-model="firstVal" @change="sync()" :disabled="!firstEnabled"
                            :class="!firstEnabled ? 'opacity-50' : ''"
                            class="w-full px-4 py-3 bg-gray-50 border border-gray-200 rounded-xl text-sm text-gray-800 focus:ring-2 focus:ring-blue-500 outline-none transition">
                            @foreach ($firstOptions as $minutes => $label)
                                <option value="{{ $minutes }}" @selected($minutes === $firstVal)>{{ $label }}</option>
                            @endforeach
                        </select>
                        @error('first_reminder_minutes_before')
                            <p class="text-xs text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="p-4 rounded-xl border border-gray-200 bg-gray-50/50 space-y-2">
                        <div class="flex items-center justify-between">
                            <span class="block text-xs font-semibold text-gray-600">Second Reminder</span>
                            <label class="relative inline-flex items-center cursor-pointer">
                                <input type="checkbox" x-model="secondEnabled" class="sr-only">
                                <span class="block rounded-full"
                                    :style="secondEnabled
                                        ? 'width:36px;height:20px;background-color:#2563eb;transition:background-color .2s'
                                        : 'width:36px;height:20px;background-color:#cbd5e1;transition:background-color .2s'">
                                    <span class="block rounded-full bg-white"
                                        :style="(secondEnabled ? 'transform:translateX(16px)' : 'transform:translateX(0)') + ';position:absolute;top:2px;left:2px;width:16px;height:16px;box-shadow:0 1px 2px rgba(0,0,0,.2);transition:transform .2s'"></span>
                                </span>
                            </label>
                        </div>
                        <select x-model="secondVal" @change="sync()" :disabled="!secondEnabled"
                            :class="!secondEnabled ? 'opacity-50' : ''"
                            class="w-full px-4 py-3 bg-gray-50 border border-gray-200 rounded-xl text-sm text-gray-800 focus:ring-2 focus:ring-blue-500 outline-none transition">
                            @foreach ($secondOptions as $minutes => $label)
                                <option value="{{ $minutes }}" @selected($minutes === $secondVal)>{{ $label }}</option>
                            @endforeach
                        </select>
                        @error('second_reminder_minutes_before')
                            <p class="text-xs text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <p x-show="error" x-text="error" class="text-xs font-semibold text-red-600"></p>
                </div>

                <div class="px-5 sm:px-8 py-5 sm:py-6 bg-gray-50/50 flex flex-row-reverse gap-3 items-center shrink-0">
                    <button type="button" @click="open = false"
                        class="px-6 py-3 text-gray-500 font-semibold hover:text-gray-700">
                        Cancel
                    </button>
                    <button type="submit" :disabled="!!error"
                        :class="{ 'opacity-50 cursor-not-allowed': error }"
                        class="bg-blue-600 hover:bg-blue-700 text-white px-8 py-3 rounded-xl font-bold shadow-lg shadow-blue-200 transition-all transform active:scale-95">
                        <span>Save Settings</span>
                    </button>
                </div>
            </form>
            </div>
        </div>
    @endif

    <link href="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.15/index.global.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.15/index.global.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/luxon@3.5.0/build/global/luxon.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/@fullcalendar/luxon3@6.1.15/index.global.min.js"></script>
    <script>
        function initLessonCalendar() {
            const calendarEl = document.getElementById('lesson-calendar');
            if (!calendarEl) {
                return;
            }
            if (calendarEl.__fcInitialized) {
                return;
            }
            if (typeof FullCalendar === 'undefined' || typeof luxon === 'undefined' || !FullCalendar.Luxon3) {
                const error = document.getElementById('calendar-error');
                error.textContent = 'The calendar could not load. Please refresh the page or contact the school.';
                error.classList.remove('hidden');
                return;
            }

            const isAdmin = @json(auth()->user()->role === 'admin');
            const csrfToken = '{{ csrf_token() }}';
            const hasSwal = typeof Swal !== 'undefined';

            function asIsoLocal(dateObj) {
                return luxon.DateTime.fromJSDate(dateObj, { zone: 'Europe/Skopje' }).toFormat("yyyy-MM-dd'T'HH:mm:ss");
            }

            async function apiCall(url, method, payload) {
                const response = await fetch(url, {
                    method,
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                    },
                    body: JSON.stringify(payload),
                });

                if (!response.ok) {
                    let message = 'Request failed';

                    try {
                        const data = await response.json();
                        message = data.message || message;
                    } catch (e) {
                        // Keep fallback message.
                    }

                    throw new Error(message);
                }

                return response;
            }

            function toastSuccess(message) {
                if (hasSwal) {
                    Swal.fire({
                        toast: true,
                        position: 'top-end',
                        icon: 'success',
                        title: message,
                        showConfirmButton: false,
                        timer: 1800,
                    });
                    return;
                }

                console.log(message);
            }

            function toastError(message) {
                if (hasSwal) {
                    Swal.fire({
                        icon: 'error',
                        title: 'Action failed',
                        text: message,
                    });
                    return;
                }

                alert(message);
            }

            const calendar = new FullCalendar.Calendar(calendarEl, {
                initialView: 'dayGridMonth',
                timeZone: @js($calendarTimezone),
                nowIndicator: true,
                height: 620,
                editable: isAdmin,
                eventDurationEditable: isAdmin,
                headerToolbar: {
                    left: 'prev,next today',
                    center: 'title',
                    right: 'dayGridMonth,timeGridWeek,timeGridDay'
                },
                events: '{{ route('lesson-schedule.events') }}',
                eventSourceFailure: function () {
                    if (!window.__lessonsReloadTried) {
                        window.__lessonsReloadTried = true;
                        setTimeout(function () {
                            calendar.refetchEvents();
                        }, 500);
                        return;
                    }
                    toastError('Unable to load lessons. Please contact the school if the problem persists.');
                },
                eventTimeFormat: {
                    hour: '2-digit',
                    minute: '2-digit',
                    meridiem: false
                },
                eventDrop: async function (info) {
                    try {
                        await apiCall(`{{ url('/lesson-schedule/events') }}/${info.event.id}`, 'PATCH', {
                            starts_at: asIsoLocal(info.event.start),
                            ends_at: asIsoLocal(info.event.end),
                        });
                        toastSuccess('Lesson rescheduled.');
                    } catch (e) {
                        info.revert();
                        toastError(e.message || 'Unable to reschedule this lesson.');
                    }
                },
                eventResize: async function (info) {
                    try {
                        await apiCall(`{{ url('/lesson-schedule/events') }}/${info.event.id}`, 'PATCH', {
                            starts_at: asIsoLocal(info.event.start),
                            ends_at: asIsoLocal(info.event.end),
                        });
                        toastSuccess('Lesson duration updated.');
                    } catch (e) {
                        info.revert();
                        toastError(e.message || 'Unable to update lesson duration.');
                    }
                },
                eventClick: async function (info) {
                    if (!isAdmin) {
                        return;
                    }

                    const note = info.event.extendedProps.note ? `<br><br><strong>Note:</strong> ${info.event.extendedProps.note}` : '';
                    let confirmed = false;

                    if (hasSwal) {
                        const result = await Swal.fire({
                            title: 'Cancel lesson?',
                            html: `Cancel lesson for <strong>${info.event.title}</strong>?${note}`,
                            icon: 'warning',
                            showCancelButton: true,
                            confirmButtonText: 'Yes, cancel',
                            cancelButtonText: 'Keep it',
                            reverseButtons: true,
                        });

                        confirmed = !!result.isConfirmed;
                    } else {
                        confirmed = window.confirm(`Cancel lesson for ${info.event.title}?`);
                    }

                    if (!confirmed) {
                        return;
                    }

                    try {
                        await apiCall(`{{ url('/lesson-schedule/events') }}/${info.event.id}`, 'DELETE', {});
                        info.event.remove();
                        toastSuccess('Lesson cancelled.');
                    } catch (e) {
                        toastError(e.message || 'Unable to cancel this lesson.');
                    }
                },
                dateClick: function (info) {
                    if (!isAdmin) {
                        return;
                    }

                    window.dispatchEvent(new CustomEvent('open-schedule-drawer', {
                        detail: info.dateStr.slice(0, 10),
                    }));
                }
            });

            calendar.render();
            calendarEl.__fcInitialized = true;

            if (isAdmin) {
                const reminderSummaryEl = document.getElementById('header-reminder-summary');
                const drawerReminderText = document.getElementById('drawer-reminder-text');

                function shortLabel(totalMinutes) {
                    const minutes = Number(totalMinutes);
                    const map = { 1440: '24h', 720: '12h', 360: '6h', 120: '2h', 60: '1h', 30: '30m', 15: '15m' };

                    if (map[minutes]) {
                        return map[minutes];
                    }
                    if (minutes % 60 === 0) {
                        return (minutes / 60) + 'h';
                    }

                    return minutes + 'm';
                }

                function updateReminderSummary(firstVal, secondVal) {
                    const summary = shortLabel(firstVal) + ' & ' + shortLabel(secondVal);

                    if (reminderSummaryEl) {
                        reminderSummaryEl.textContent = summary;
                    }
                    if (drawerReminderText) {
                        drawerReminderText.textContent = summary + ' before';
                    }
                }

                const reminderForm = document.getElementById('reminder-settings-form');
                if (reminderForm) {
                    const firstSelect = reminderForm.querySelector('select[x-model="firstVal"]');
                    const secondSelect = reminderForm.querySelector('select[x-model="secondVal"]');

                    function persistSummary() {
                        if (firstSelect && secondSelect) {
                            updateReminderSummary(firstSelect.value, secondSelect.value);
                        }
                    }

                    if (firstSelect) {
                        firstSelect.addEventListener('change', persistSummary);
                    }
                    if (secondSelect) {
                        secondSelect.addEventListener('change', persistSummary);
                    }
                }
            }
        }

        window.addEventListener('load', initLessonCalendar);
        window.addEventListener('livewire:navigated', initLessonCalendar);
    </script>
</x-app-layout>