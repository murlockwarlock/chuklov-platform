<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Http\Requests\RecordPortalClientConsentsRequest;
use App\Http\Requests\UpdateClientB2bAnswerRequest;
use App\Http\Requests\UpdateClientCurrencyPreferenceRequest;
use App\Http\Requests\UpdateClientProfileRequest;
use App\Modules\Broadcasts\Application\SetClientB2bSpecialistAnswer;
use App\Modules\Broadcasts\Domain\Enums\B2bSpecialistAnswer;
use App\Modules\ClientPortal\Application\ClientPortalContext;
use App\Modules\ClientPortal\Application\GetClientProfile;
use App\Modules\ClientPortal\Application\UpdateClientCurrencyPreference;
use App\Modules\Identity\Application\ListPublishedLegalDocuments;
use App\Modules\Identity\Application\RecordPortalClientConsents;
use App\Modules\Identity\Application\SetClientAvatar;
use App\Modules\Identity\Application\UpdateClientProfileFromPortal;
use App\Modules\Identity\Domain\Enums\ConsentSubject;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    public function show(
        GetClientProfile $profile,
        Request $request,
    ): Response {
        $request->validate(['return_to' => ['sometimes', 'string', 'in:patient_invitation']]);
        $data = $profile->handle();
        if ($request->query('return_to') === 'patient_invitation') {
            $data['urls']['update'] = route('portal.profile.update', ['return_to' => 'patient_invitation']);
        }
        Inertia::encryptHistory();
        session()->pull('telegram_link_url');
        session()->pull('telegram_link_error');

        return Inertia::render('Portal/Profile', [
            ...$data,
            'saved' => (bool) session()->pull('profile_saved', false),
            'consentsSaved' => (bool) session()->pull('consents_saved', false),
            'currencySaved' => (bool) session()->pull('currency_saved', false),
            'avatarSaved' => (bool) session()->pull('avatar_saved', false),
            'attributionSaved' => (bool) session()->pull('attribution_saved', false),
        ]);
    }

    public function avatar(
        Request $request,
        ClientPortalContext $clientContext,
        SetClientAvatar $setAvatar,
    ): RedirectResponse {
        $data = $request->validate([
            'file' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'upload_key' => ['required', 'uuid'],
        ]);
        $setAvatar->handle(
            actor: $clientContext->client(),
            client: $clientContext->client(),
            file: $data['file'],
            uploadKey: (string) $data['upload_key'],
            source: 'client_upload',
        );

        return to_route('portal.profile')->with('avatar_saved', true);
    }

    public function update(
        UpdateClientProfileRequest $request,
        ClientPortalContext $clientContext,
        UpdateClientProfileFromPortal $updateProfile,
    ): RedirectResponse {
        $request->validate(['return_to' => ['sometimes', 'string', 'in:patient_invitation']]);
        $validated = $request->validated();
        $updateProfile->handle($clientContext->client(), $validated, array_keys($validated));

        return to_route($request->query('return_to') === 'patient_invitation' ? 'portal.family.invitation' : 'portal.profile')->with('profile_saved', true);
    }

    public function consents(
        RecordPortalClientConsentsRequest $request,
        ClientPortalContext $clientContext,
        RecordPortalClientConsents $recordConsents,
        ListPublishedLegalDocuments $legalDocuments,
    ): RedirectResponse {
        $validated = $request->validated();
        $answers = $validated['consents'];
        if (array_key_exists('marketing_consent', $validated)) {
            $marketingDocument = $legalDocuments->handle($clientContext->client()->language)
                ->first(fn ($document): bool => $document->document_type === ConsentSubject::Marketing->value);
            if ($marketingDocument !== null) {
                $answers[] = [
                    'legal_document_id' => (int) $marketingDocument->getKey(),
                    'granted' => (bool) $validated['marketing_consent'],
                ];
            }
        }
        $recordConsents->handle($clientContext->client(), $answers);

        return to_route('portal.profile')->with('consents_saved', true);
    }

    public function currency(UpdateClientCurrencyPreferenceRequest $request, UpdateClientCurrencyPreference $preference): RedirectResponse
    {
        $preference->handle($request->validated('preferred_currency'));

        return to_route('portal.profile')->with('currency_saved', true);
    }

    public function b2bAnswer(
        UpdateClientB2bAnswerRequest $request,
        ClientPortalContext $clientContext,
        SetClientB2bSpecialistAnswer $setAnswer,
    ): RedirectResponse {
        $setAnswer->handle(
            actor: $clientContext->client(),
            client: $clientContext->client(),
            answer: B2bSpecialistAnswer::from($request->validated('b2b_specialist_answer')),
            source: 'portal',
        );

        $route = $request->validated('return_to') === 'b2b'
            ? 'portal.b2b'
            : 'portal.profile';

        return to_route($route)->with('b2b_answer_saved', true);
    }
}
