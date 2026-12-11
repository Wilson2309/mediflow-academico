<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreUserInvitationRequest;
use App\Models\UserInvitation;
use App\Services\UserInvitationService;
use Illuminate\Http\RedirectResponse;

class UserInvitationController extends Controller
{
    public function store(StoreUserInvitationRequest $request, UserInvitationService $service): RedirectResponse
    {
        $validated = $request->validated();
        $primaryClinicId = (int) $request->user()->activeClinicId();
        $clinicIds = array_values(array_unique(array_map(
            'intval',
            array_merge([$primaryClinicId], $validated['clinic_ids'] ?? []),
        )));

        $service->create($request->user(), $validated, $clinicIds);

        return redirect()->route('users.index')->with('success', 'Invitación enviada correctamente.');
    }

    public function resend(UserInvitation $userInvitation, UserInvitationService $service): RedirectResponse
    {
        $service->resend(request()->user(), $userInvitation);

        return back()->with('success', 'Invitación renovada y reenviada correctamente.');
    }

    public function revoke(UserInvitation $userInvitation, UserInvitationService $service): RedirectResponse
    {
        $service->revoke(request()->user(), $userInvitation);

        return back()->with('success', 'Invitación revocada correctamente.');
    }
}
