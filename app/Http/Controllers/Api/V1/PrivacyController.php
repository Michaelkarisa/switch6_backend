<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AccountDeletionService;
use App\Services\ApiResponseService as Api;
use App\Services\AuditLogService;
use App\Services\PrivacyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Data-protection rights: see how data is handled, what you agreed to, a copy of your data, and deleting your account. */
class PrivacyController extends Controller
{
    public function __construct(
        private PrivacyService $privacy,
        private AccountDeletionService $deletion,
        private AuditLogService $audit,
    ) {}

    /** GET /v1/privacy/data-handling (public) */
    public function dataHandling(): JsonResponse
    {
        return Api::success($this->privacy->dataHandling(), 'Data handling fetched successfully');
    }

    /** GET /v1/user/privacy */
    public function show(Request $request): JsonResponse
    {
        return Api::success([
            'consents'      => $this->privacy->currentConsents($request->user()),
            'legal_version' => $this->privacy->legalVersion(),
            'delete_blockers' => $this->deletion->blockers($request->user()),
        ], 'Privacy settings fetched successfully');
    }

    /** PUT /v1/user/consents: grant or withdraw one optional consent */
    public function updateConsent(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type'    => ['required', 'in:terms_privacy,marketing,cookies_preferences,cookies_analytics'],
            'granted' => ['required', 'boolean'],
            'version' => ['nullable', 'string', 'max:20'],
        ]);

        // Agreeing to the Terms and Privacy Policy is the condition of having an account: it can be renewed, not withdrawn.
        // (Withdrawing it means closing the account, which is what "Delete account" does.)
        if ($data['type'] === 'terms_privacy' && ! $data['granted']) {
            throw \Illuminate\Validation\ValidationException::withMessages(['granted' => 'To withdraw this agreement, delete your account.']);
        }

        $this->privacy->recordConsent($request->user(), $data['type'], (bool) $data['granted'], $data['version'] ?? null, $request);

        return Api::success($this->privacy->currentConsents($request->user()), 'Your choice has been saved');
    }

    /** GET /v1/user/data-export: a copy of everything we hold, as a JSON file */
    public function export(Request $request): Response
    {
        $user = $request->user();
        $this->audit->log('data_exported', 'privacy', 'Personal data export downloaded', [], $user);

        $json = json_encode($this->privacy->export($user), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return response($json, 200, [
            'Content-Type'        => 'application/json; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="dimbacast-my-data-' . now()->format('Y-m-d') . '.json"',
            'Cache-Control'       => 'no-store',
        ]);
    }

    /** POST /v1/user/account/delete/request  { password } → emails a code */
    public function requestDeletion(Request $request): JsonResponse
    {
        $data = $request->validate(['password' => ['required', 'string']]);

        return Api::success($this->deletion->request($request->user(), $data['password']), 'We emailed you a confirmation code.');
    }

    /** POST /v1/user/account/delete/confirm  { code } → deletes the account */
    public function confirmDeletion(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'digits:6']]);

        $this->deletion->confirm($request->user(), $data['code']);

        return Api::success(null, 'Your account has been deleted.');
    }
}
