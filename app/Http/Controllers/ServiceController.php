<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreServiceRequest;
use App\Http\Requests\UpdateServiceRequest;
use App\Models\Service;
use App\Services\BranchReadScope;
use App\Services\ServiceBranchManagementService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ServiceController extends Controller
{
    public function __construct(private ServiceBranchManagementService $management) {}

    public function index(Request $request): View
    {
        $clinicId = $this->management->clinic($request->user(), 'services.view')->id;
        $search = trim((string) $request->query('search'));
        $status = $request->query('status');

        $services = Service::query()
            ->where('clinic_id', $clinicId)
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%");
                });
            })
            ->when(in_array($status, ['active', 'inactive'], true), fn ($query) => $query->where('status', $status))
            ->latest()
            ->paginate(10)
            ->withQueryString();

        return view('services.index', [
            'services' => $services,
            'search' => $search,
            'status' => $status,
        ]);
    }

    public function create(): View
    {
        return view('services.create', $this->management->formContext(auth()->user()));
    }

    public function store(StoreServiceRequest $request): RedirectResponse
    {
        $this->management->save($request->user(), $request->validated());

        return redirect()
            ->route('services.index')
            ->with('success', 'Servicio médico creado correctamente.');
    }

    public function show(Service $service): View
    {
        $clinicId = $this->management->authorizeService(auth()->user(), $service, 'services.view')->id;

        return view('services.show', [
            'branches' => $this->management->visibleBranches(auth()->user(), $service),
            'service' => $service->load(['doctors.user', 'doctors.specialty'])->loadCount([
                'appointments' => fn ($query) => BranchReadScope::forActor(auth()->user(), 'services.view')->appointments($query),
                'payments' => fn ($query) => BranchReadScope::forActor(auth()->user(), 'services.view')->payments($query),
            ]),
        ]);
    }

    public function edit(Service $service): View
    {
        $context = $this->management->formContext(auth()->user(), $service);

        return view('services.edit', [
            'service' => $service->load('doctors'),
            ...$context,
        ]);
    }

    public function update(UpdateServiceRequest $request, Service $service): RedirectResponse
    {
        $this->management->save($request->user(), $request->validated(), $service);

        return redirect()
            ->route('services.show', $service)
            ->with('success', 'Servicio médico actualizado correctamente.');
    }

    public function destroy(Service $service): RedirectResponse
    {
        $this->management->delete(auth()->user(), $service);

        return redirect()
            ->route('services.index')
            ->with('success', 'Servicio médico eliminado correctamente.');
    }
}
