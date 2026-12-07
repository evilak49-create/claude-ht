<?php

namespace App\Http\Controllers;

use App\Models\RentalProject;
use App\Services\RentalMailRules;
use App\Services\RentalOutlook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

class RentalOutlookController
{
    public function authorizeMailbox(Request $request, RentalOutlook $outlook): JsonResponse
    {
        [$project, $email] = $this->details($request);

        return response()->json(['data' => ['url' => $outlook->authorize($request->user()->id, $project->id, $email)]]);
    }

    public function status(Request $request, RentalOutlook $outlook): JsonResponse
    {
        [$project, $email] = $this->details($request);

        return response()->json(['data' => ['authorized' => $outlook->credential($request->user()->id, $project->id, $email) !== null]]);
    }

    public function callback(Request $request, RentalOutlook $outlook): RedirectResponse
    {
        $context = $outlook->context((string) $request->query('state'));
        $result = 'failed';
        if ($context && is_string($code = $request->query('code')) && strlen($code) <= 4096) {
            try {
                $outlook->exchange($context, $code);
                $result = 'success';
            } catch (Throwable) {
                // OAuth responses can contain credentials and must not enter logs.
            }
        }
        $target = rtrim(config('app.url'), '/').'/';
        if ($context) {
            $target .= '?rental_outlook='.$result.'#/rent/'.$context['project'];
        }

        return redirect()->away($target)->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    private function details(Request $request): array
    {
        $data = $request->validate(['project_id' => ['required', 'integer'], 'email' => ['required', 'email', 'max:254']]);
        $project = RentalProject::query()->where('is_open', true)->whereNotNull('official_mail_domain')->findOrFail($data['project_id']);
        $email = strtolower($data['email']);
        if (RentalMailRules::provider($email) !== 'outlook') {
            throw ValidationException::withMessages(['email' => '请填写 Outlook 邮箱。']);
        }

        return [$project, $email];
    }
}
