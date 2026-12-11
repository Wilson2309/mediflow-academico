<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidUserInvitationException;
use App\Http\Requests\AcceptExistingUserInvitationRequest;
use App\Http\Requests\AcceptNewUserInvitationRequest;
use App\Models\User;
use App\Services\UserInvitationAcceptanceService;
use App\Services\UserInvitationService;
use App\Support\Identity\ClinicalInvitationRoles;
use App\Support\Identity\EmailNormalizer;
use App\Support\Identity\UserInvitationAcceptanceContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class UserInvitationAcceptanceController extends Controller
{
    public function consume(
        string $token,
        Request $request,
        UserInvitationService $invitations,
        UserInvitationAcceptanceContext $context,
    ): RedirectResponse {
        $invitation = $invitations->findPendingByToken($token);

        if (! $invitation) {
            $context->forget($request);

            return $this->invalidRedirect();
        }

        $context->remember($request, $invitation);

        return redirect()->route('invitations.accept.form');
    }

    public function show(Request $request, UserInvitationAcceptanceContext $context): View
    {
        $invitation = $context->invitation($request);
        $state = 'invalid';

        if ($invitation) {
            $candidate = $invitation->existing_user_id !== null
                ? User::query()->find($invitation->existing_user_id)
                : User::query()->where('email', EmailNormalizer::normalize($invitation->email))->first();

            if ($candidate?->status === 'inactive') {
                $context->forget($request);
                $invitation = null;
            } elseif ($candidate) {
                if (! $request->user()) {
                    $request->session()->put('url.intended', route('invitations.accept.form', absolute: false));
                    $state = 'existing_login';
                } elseif ((int) $request->user()->getKey() === (int) $candidate->getKey()
                    && EmailNormalizer::normalize($request->user()->email) === EmailNormalizer::normalize($invitation->email)) {
                    $state = 'existing_ready';
                } else {
                    $state = 'wrong_account';
                }
            } elseif ($request->user()) {
                $state = 'wrong_account';
            } else {
                $state = 'new_user';
            }
        }

        return view('auth.invitations.accept', [
            'invitation' => $invitation,
            'state' => $state,
            'roleLabel' => $invitation
                ? ClinicalInvitationRoles::label((string) $invitation->role?->name)
                : null,
        ]);
    }

    public function acceptNew(
        AcceptNewUserInvitationRequest $request,
        UserInvitationAcceptanceContext $context,
        UserInvitationAcceptanceService $acceptance,
    ): RedirectResponse {
        $invitation = $context->invitation($request);

        if (! $invitation) {
            return $this->invalidRedirect();
        }

        try {
            $acceptance->acceptNew(
                (int) $invitation->getKey(),
                (string) $request->validated('password'),
                $request->user(),
            );
        } catch (InvalidUserInvitationException $exception) {
            $context->forget($request);

            return $this->invalidRedirect($exception);
        }

        $context->forget($request);
        $request->session()->forget('url.intended');

        return redirect()
            ->route('login')
            ->with('status', 'Tu cuenta fue creada correctamente. Ya puedes iniciar sesión.');
    }

    public function acceptExisting(
        AcceptExistingUserInvitationRequest $request,
        UserInvitationAcceptanceContext $context,
        UserInvitationAcceptanceService $acceptance,
    ): RedirectResponse {
        $invitation = $context->invitation($request);

        if (! $invitation) {
            return $this->invalidRedirect();
        }

        if (! $request->user()) {
            $request->session()->put('url.intended', route('invitations.accept.form', absolute: false));

            return redirect()->route('login');
        }

        try {
            $acceptance->acceptExisting((int) $invitation->getKey(), $request->user());
        } catch (InvalidUserInvitationException $exception) {
            $context->forget($request);

            return $this->invalidRedirect($exception);
        }

        $context->forget($request);
        $request->session()->forget('url.intended');

        return redirect()
            ->route('dashboard')
            ->with('success', 'La invitación fue aceptada correctamente.');
    }

    private function invalidRedirect(?InvalidUserInvitationException $exception = null): RedirectResponse
    {
        return redirect()
            ->route('invitations.accept.form')
            ->withErrors([
                'invitation' => ($exception ?? new InvalidUserInvitationException)->getMessage(),
            ]);
    }
}
