@php
    $prefillPatientId = $prefillPatientId ?? null;
    $statusLabels = [
        'scheduled' => 'Programada',
        'confirmed' => 'Confirmada',
        'completed' => 'Completada',
        'cancelled' => 'Cancelada',
        'no_show' => 'No asistió',
    ];
    $selectedPatientData = $selectedPatient ? [
        'id' => $selectedPatient->id,
        'label' => trim($selectedPatient->full_name),
        'identification' => $selectedPatient->identification_number,
        'contact' => $selectedPatient->phone ?: $selectedPatient->email,
    ] : null;
    $selectedDoctorData = $selectedDoctor ? [
        'id' => $selectedDoctor->id,
        'label' => $selectedDoctor->name,
        'specialty' => $selectedDoctor->specialty?->name,
        'license' => $selectedDoctor->license_number,
    ] : null;
    $serviceOptions = $services->map(fn ($service) => $service->only(['id', 'name', 'price', 'duration_minutes']))->values();
@endphp

<div
    class="grid gap-5 p-5 md:grid-cols-2"
    x-data="mediflowAppointmentForm({
        serviceSearchUrl: @js(route('appointments.services.search')),
        services: @js($serviceOptions),
        branchId: @js($branchInputId),
        patientSearchUrl: @js(route('appointments.patients.search')),
        doctorSearchUrl: @js(route('appointments.doctors.search')),
        availabilityUrl: @js(route('appointments.availability')),
        appointmentId: @js($appointment?->id),
        rescheduling: @js(!$appointment || session()->hasOldInput('branch_id')),
        selectedPatient: @js($selectedPatientData),
        selectedDoctor: @js($selectedDoctorData),
        patientId: @js($patientInputId),
        doctorId: @js($doctorInputId),
        serviceId: @js($serviceInputId),
        date: @js(old('appointment_date', $appointment?->appointment_date?->format('Y-m-d') ?? '')),
        startTime: @js(old('start_time', $appointment ? substr((string) $appointment->start_time, 0, 5) : '')),
    })"
    x-init="init()"
>
    @if ($appointment)
        <div class="md:col-span-2 rounded-lg border border-slate-200 bg-slate-50 p-4" x-show="!rescheduling">
            <p class="font-semibold">{{ $appointment->patient?->full_name }} · {{ $appointment->doctor?->name }}</p>
            <p>{{ $appointment->appointment_date->format('d/m/Y') }} · {{ substr($appointment->start_time, 0, 5) }} · {{ $appointment->branch?->name ?? 'Sucursal histórica no determinada' }}</p>
            <p class="text-sm">{{ $appointment->service?->name ?? 'Sin servicio histórico' }}. Puedes guardar notas y estados permitidos conservando esta información.</p>
            <button type="button" x-on:click="rescheduling = true; clearAvailability()" class="mt-2 font-semibold text-blue-600">Reprogramar o cambiar datos de atención</button>
        </div>
    @endif
    <div class="md:col-span-2 grid gap-5 md:grid-cols-2" x-show="rescheduling">
    <div class="md:col-span-2">
        <label for="branch_id" class="mb-2 block text-sm font-semibold">Sucursal *</label>
        <select id="branch_id" name="branch_id" x-model="branchId" x-on:change="handleBranchChange()" :disabled="!rescheduling" class="w-full rounded-lg border-slate-200">
            <option value="">Seleccione una sucursal</option>
            @foreach ($branches as $branch)
                <option value="{{ $branch->id }}">{{ $branch->name }}</option>
            @endforeach
        </select>
        @error('branch_id') <p class="mt-2 text-sm text-red-500">{{ $message }}</p> @enderror
    </div>
    <div>
        <label for="patient_search" class="mb-2 block text-sm font-semibold text-[#0F172A]">Paciente *</label>
        <input id="patient_search" type="search" x-model="patientQuery" x-on:input.debounce.250ms="searchPatients()" x-on:focus="searchPatients()" placeholder="Buscar por nombre, cédula, teléfono o correo" autocomplete="off" class="w-full rounded-lg border-[#E2E8F0] bg-[#F8FAFC] text-sm focus:border-[#2563EB] focus:ring-[#2563EB]">
        <input type="hidden" id="patient_id" name="patient_id" x-model="patientId" :disabled="!rescheduling">
        <div x-show="patientResults.length" class="mt-2 max-h-56 overflow-y-auto rounded-lg border border-[#E2E8F0] bg-white shadow-sm" x-cloak>
            <template x-for="patient in patientResults" :key="patient.id">
                <button type="button" x-on:click="selectPatient(patient)" class="block w-full border-b border-[#E2E8F0] px-3 py-2 text-left text-sm last:border-b-0 hover:bg-[#F8FAFC]">
                    <span class="block font-semibold text-[#0F172A]" x-text="patient.label"></span>
                    <span class="block text-xs text-[#475569]" x-text="[patient.identification || 'Sin identificación', patient.contact || 'Sin contacto'].join(' · ')"></span>
                </button>
            </template>
        </div>
        <p class="mt-2 text-xs text-[#475569]">Escriba al menos parte del nombre, cédula, teléfono o correo.</p>
        @error('patient_id') <p class="mt-2 text-sm text-[#EF4444]">{{ $message }}</p> @enderror
    </div>

    <div>
        <label for="service_id" class="mb-2 block text-sm font-semibold text-[#0F172A]">Servicio *</label>
        <select id="service_id" name="service_id" :disabled="!rescheduling || !branchId" x-model="serviceId" x-on:change="handleServiceChange()" class="w-full rounded-lg border-[#E2E8F0] bg-[#F8FAFC] text-sm focus:border-[#2563EB] focus:ring-[#2563EB]">
            <option value="">Seleccione un servicio</option>
            <template x-for="service in serviceOptions" :key="service.id">
                <option :value="String(service.id)" :data-price="service.price" x-text="service.name + ' - $' + Number(service.price).toFixed(2) + ' · ' + service.duration_minutes + ' min'"></option>
            </template>
        </select>
        <p class="mt-2 text-xs text-[#475569]">Seleccione un servicio para cargar médicos compatibles y horarios disponibles.</p>
        @error('service_id') <p class="mt-2 text-sm text-[#EF4444]">{{ $message }}</p> @enderror
    </div>

    <div>
        <label for="doctor_search" class="mb-2 block text-sm font-semibold text-[#0F172A]">Médico *</label>
        <input id="doctor_search" type="search" x-model="doctorQuery" x-on:input.debounce.250ms="searchDoctors()" x-on:focus="searchDoctors()" :disabled="!serviceId" placeholder="Buscar por nombre, especialidad o licencia" autocomplete="off" class="w-full rounded-lg border-[#E2E8F0] bg-[#F8FAFC] text-sm disabled:cursor-not-allowed disabled:bg-slate-100 disabled:text-slate-400 focus:border-[#2563EB] focus:ring-[#2563EB]">
        <input type="hidden" id="doctor_id" name="doctor_id" x-model="doctorId" :disabled="!rescheduling">
        <p x-show="!serviceId" class="mt-2 text-xs text-[#F59E0B]" x-cloak>Seleccione primero un servicio para ver médicos compatibles.</p>
        <p x-show="doctorMessage" class="mt-2 text-xs text-[#EF4444]" x-text="doctorMessage" x-cloak></p>
        <div x-show="doctorResults.length" class="mt-2 max-h-56 overflow-y-auto rounded-lg border border-[#E2E8F0] bg-white shadow-sm" x-cloak>
            <template x-for="doctor in doctorResults" :key="doctor.id">
                <button type="button" x-on:click="selectDoctor(doctor)" class="block w-full border-b border-[#E2E8F0] px-3 py-2 text-left text-sm last:border-b-0 hover:bg-[#F8FAFC]">
                    <span class="block font-semibold text-[#0F172A]" x-text="doctor.label"></span>
                    <span class="block text-xs text-[#475569]" x-text="[doctor.specialty || 'Sin especialidad', doctor.license || 'Sin licencia'].join(' · ')"></span>
                </button>
            </template>
        </div>
        @error('doctor_id') <p class="mt-2 text-sm text-[#EF4444]">{{ $message }}</p> @enderror
    </div>

    <div>
        <label for="appointment_date" class="mb-2 block text-sm font-semibold text-[#0F172A]">Fecha *</label>
        <input id="appointment_date" name="appointment_date" :disabled="!rescheduling" type="date" x-model="date" x-on:change="loadAvailability()" class="w-full rounded-lg border-[#E2E8F0] bg-[#F8FAFC] text-sm focus:border-[#2563EB] focus:ring-[#2563EB]">
        @error('appointment_date') <p class="mt-2 text-sm text-[#EF4444]">{{ $message }}</p> @enderror
    </div>

    <div class="md:col-span-2">
        <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <label class="block text-sm font-semibold text-[#0F172A]">Hora inicio *</label>
                <p x-show="duration" class="mt-1 text-xs text-[#475569]" x-text="'Duración estimada: ' + duration + ' minutos'"></p>
            </div>
            <p x-show="availabilityMessage" class="text-sm font-semibold" :class="availabilityMessageType === 'error' ? 'text-[#EF4444]' : 'text-[#475569]'" x-text="availabilityMessage" x-cloak></p>
        </div>
        <input type="hidden" id="start_time" name="start_time" :disabled="!rescheduling" x-model="startTime" :value="startTime">
        <input type="hidden" id="end_time" x-model="endTime" :value="endTime">
        <div class="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-4 md:grid-cols-6 lg:grid-cols-8">
            <template x-for="slot in availableSlots" :key="slot">
                <button type="button" x-on:click="selectSlot(slot)" class="rounded-lg border px-3 py-2 text-sm font-semibold transition" :class="startTime === slot ? 'border-[#2563EB] bg-[#2563EB] text-white shadow-sm shadow-blue-500/20' : 'border-[#E2E8F0] bg-white text-[#0F172A] hover:border-[#2563EB] hover:text-[#2563EB]'" x-text="slot"></button>
            </template>
        </div>
        <div x-show="!availableSlots.length && serviceId && doctorId && date && !availabilityMessage" class="mt-3 rounded-lg border border-[#E2E8F0] bg-[#F8FAFC] px-4 py-3 text-sm text-[#475569]" x-cloak>No hay horarios disponibles para este médico en la fecha seleccionada.</div>
        @error('start_time') <p class="mt-2 text-sm text-[#EF4444]">{{ $message }}</p> @enderror
        @error('end_time') <p class="mt-2 text-sm text-[#EF4444]">{{ $message }}</p> @enderror
    </div>

    </div>
    @error('appointment') <p class="md:col-span-2 text-sm text-red-500">{{ $message }}</p> @enderror
    <div>
        <label for="status" class="mb-2 block text-sm font-semibold text-[#0F172A]">Estado *</label>
        <select id="status" name="status" class="w-full rounded-lg border-[#E2E8F0] bg-[#F8FAFC] text-sm focus:border-[#2563EB] focus:ring-[#2563EB]">
            @foreach ($statusLabels as $value => $label)
                <option value="{{ $value }}" @selected(old('status', $appointment?->status ?? 'scheduled') === $value)>{{ $label }}</option>
            @endforeach
        </select>
        @error('status') <p class="mt-2 text-sm text-[#EF4444]">{{ $message }}</p> @enderror
    </div>

    <div class="md:col-span-2">
        <label for="reason" class="mb-2 block text-sm font-semibold text-[#0F172A]">Motivo</label>
        <textarea id="reason" name="reason" rows="3" class="w-full rounded-lg border-[#E2E8F0] bg-[#F8FAFC] text-sm focus:border-[#2563EB] focus:ring-[#2563EB]">{{ old('reason', $appointment?->reason) }}</textarea>
        @error('reason') <p class="mt-2 text-sm text-[#EF4444]">{{ $message }}</p> @enderror
    </div>
    <div class="md:col-span-2">
        <label for="notes" class="mb-2 block text-sm font-semibold text-[#0F172A]">Notas</label>
        <textarea id="notes" name="notes" rows="3" class="w-full rounded-lg border-[#E2E8F0] bg-[#F8FAFC] text-sm focus:border-[#2563EB] focus:ring-[#2563EB]">{{ old('notes', $appointment?->notes) }}</textarea>
        @error('notes') <p class="mt-2 text-sm text-[#EF4444]">{{ $message }}</p> @enderror
    </div>
    @error('clinic_id') <p class="md:col-span-2 text-sm text-[#EF4444]">{{ $message }}</p> @enderror
</div>
<div class="flex flex-col-reverse gap-3 border-t border-[#E2E8F0] px-5 py-4 sm:flex-row sm:justify-end">
    <a href="{{ route('appointments.index') }}" class="inline-flex items-center justify-center rounded-lg border border-[#E2E8F0] px-4 py-3 text-sm font-semibold text-[#475569]">Cancelar</a>
    <button type="submit" class="inline-flex items-center justify-center rounded-lg bg-[#2563EB] px-4 py-3 text-sm font-semibold text-white shadow-sm shadow-blue-500/20 transition hover:bg-blue-700">{{ $buttonText }}</button>
</div>

<script>
    window.mediflowAppointmentForm = function (config) {
        return {
            rescheduling: config.rescheduling,
            branchId: config.branchId || '',
            serviceOptions: config.services || [],
            patientId: config.patientId || '',
            doctorId: config.doctorId || '',
            serviceId: config.serviceId || '',
            date: config.date || '',
            startTime: config.startTime || '',
            endTime: '',
            duration: null,
            patientQuery: config.selectedPatient ? config.selectedPatient.label : '',
            doctorQuery: config.selectedDoctor ? config.selectedDoctor.label : '',
            patientResults: [],
            doctorResults: [],
            availableSlots: [],
            availabilityMessage: '',
            availabilityMessageType: 'info',
            doctorMessage: '',
            async init() {
                if (!this.rescheduling) return;
                if (!this.serviceId) {
                    this.clearDoctorAndAvailability('Seleccione primero un servicio para ver médicos compatibles.');
                    return;
                }

                if (this.doctorId && this.date) {
                    await this.loadAvailability();
                }
            },
            async handleBranchChange() {
                this.serviceId = '';
                this.clearDoctorAndAvailability('Seleccione un servicio de la sucursal.');
                this.serviceOptions = [];
                if (!this.branchId) return;
                const branch = this.branchId;
                const response = await fetch(config.serviceSearchUrl + '?' + new URLSearchParams({ branch_id: branch }), { headers: { Accept: 'application/json' } });
                if (branch === this.branchId) this.serviceOptions = response.ok ? await response.json() : [];
            },
            async searchPatients() {
                const response = await fetch(config.patientSearchUrl + '?' + new URLSearchParams({ q: this.patientQuery || '' }), { headers: { Accept: 'application/json' } });
                this.patientResults = response.ok ? await response.json() : [];
            },
            selectPatient(patient) {
                this.patientId = String(patient.id);
                this.patientQuery = patient.label;
                this.patientResults = [];
            },
            async searchDoctors() {
                this.doctorMessage = '';
                if (!this.serviceId) {
                    this.clearDoctorAndAvailability('Seleccione primero un servicio para ver médicos compatibles.');
                    return;
                }

                const branch = this.branchId, service = this.serviceId, query = this.doctorQuery;
                const response = await fetch(config.doctorSearchUrl + '?' + new URLSearchParams({ q: query || '', branch_id: branch, service_id: service }), { headers: { Accept: 'application/json' } });
                const results = response.ok ? await response.json() : [];
                if (branch !== this.branchId || service !== this.serviceId || query !== this.doctorQuery) return;
                this.doctorResults = results;
                if (this.doctorResults.length === 0) {
                    this.doctorMessage = 'No hay médicos compatibles con ese servicio.';
                }
            },
            selectDoctor(doctor) {
                if (!this.serviceId) {
                    this.clearDoctorAndAvailability('Seleccione primero un servicio para ver médicos compatibles.');
                    return;
                }

                this.doctorId = String(doctor.id);
                this.doctorQuery = doctor.label;
                this.doctorResults = [];
                this.doctorMessage = '';
                this.loadAvailability();
            },
            async handleServiceChange() {
                this.clearAvailability();

                if (!this.serviceId) {
                    this.clearDoctorAndAvailability('Seleccione primero un servicio para ver médicos compatibles.');
                    return;
                }

                const previousDoctorId = this.doctorId;
                await this.searchDoctors();

                if (previousDoctorId && !this.doctorResults.some((doctor) => String(doctor.id) === String(previousDoctorId))) {
                    this.doctorId = '';
                    this.doctorQuery = '';
                    this.doctorMessage = 'Este médico no ofrece el servicio seleccionado.';
                }

                await this.loadAvailability();
            },
            async loadAvailability() {
                this.clearAvailability();

                if (!this.serviceId) {
                    this.clearDoctorAndAvailability('Seleccione primero un servicio para ver médicos compatibles.');
                    return;
                }

                if (!this.doctorId || !this.date) {
                    return;
                }

                const params = {
                    branch_id: this.branchId,
                    doctor_id: this.doctorId,
                    service_id: this.serviceId,
                    date: this.date,
                };
                if (config.appointmentId && String(config.doctorId) === String(this.doctorId)) {
                    params.appointment_id = config.appointmentId;
                }

                const response = await fetch(config.availabilityUrl + '?' + new URLSearchParams(params), { headers: { Accept: 'application/json' } });
                const data = await response.json();
                if (String(params.branch_id) !== String(this.branchId) || String(params.doctor_id) !== String(this.doctorId) || String(params.service_id) !== String(this.serviceId) || params.date !== this.date) return;

                if (!response.ok) {
                    this.setAvailabilityMessage(data.message || 'No se pudo consultar la disponibilidad.', 'error');
                    return;
                }

                this.availableSlots = data.available_slots || [];
                this.duration = data.duration || null;

                if (!this.availableSlots.length) {
                    this.setAvailabilityMessage(data.message || 'No hay horarios disponibles para este médico en la fecha seleccionada.', 'error');
                    this.startTime = '';
                    this.endTime = '';
                    return;
                }

                if (this.startTime && !this.availableSlots.includes(this.startTime)) {
                    this.startTime = '';
                    this.endTime = '';
                    this.setAvailabilityMessage('El médico ya tiene una cita programada en esa hora.', 'error');
                    return;
                }

                this.availabilityMessage = '';
                this.availabilityMessageType = 'info';
                this.syncEndTime();
            },
            selectSlot(slot) {
                this.startTime = slot;
                this.availabilityMessage = '';
                this.availabilityMessageType = 'info';
                this.syncEndTime();
            },
            clearDoctorAndAvailability(message) {
                this.doctorId = '';
                this.doctorQuery = '';
                this.doctorResults = [];
                this.doctorMessage = message;
                this.clearAvailability();
            },
            clearAvailability() {
                this.availableSlots = [];
                this.startTime = '';
                this.endTime = '';
                this.duration = null;
                this.availabilityMessage = '';
                this.availabilityMessageType = 'info';
            },
            setAvailabilityMessage(message, type = 'info') {
                this.availabilityMessage = message;
                this.availabilityMessageType = type;
            },
            syncEndTime() {
                if (!this.startTime || !this.duration) {
                    this.endTime = '';
                    return;
                }
                const [hours, minutes] = this.startTime.split(':').map(Number);
                const date = new Date(2000, 0, 1, hours, minutes + Number(this.duration));
                this.endTime = String(date.getHours()).padStart(2, '0') + ':' + String(date.getMinutes()).padStart(2, '0');
            },
        };
    };
</script>
