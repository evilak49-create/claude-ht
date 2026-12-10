<?php

namespace App\Http\Controllers;

use App\Models\HelpArticle;
use App\Models\RentalApplication;
use App\Models\RentalProject;
use App\Services\BusinessCalendar;
use App\Services\ContentCatalog;
use App\Services\RentalWorkflow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MemberProjectsController extends Controller
{
    public function __construct(private readonly ContentCatalog $content) {}

    public function rentalShowcase(Request $request): JsonResponse
    {
        $projects = RentalProject::query()
            ->where('show_on_home', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
        $texts = $this->projectTexts($projects, $this->language($request));

        return response()->json(['data' => $projects->map(fn (RentalProject $project) => $this->projectSummary($project, $texts))]);
    }

    public function rentalProjects(Request $request): JsonResponse
    {
        $projects = RentalProject::query()->where('is_open', true)->orderBy('sort_order')->orderBy('id')->get();
        $texts = $this->projectTexts($projects, $this->language($request));

        return response()->json(['data' => $projects->map(fn (RentalProject $project) => $this->project($project, $texts))]);
    }

    public function rentalProject(Request $request, int $project): JsonResponse
    {
        $project = RentalProject::query()->findOrFail($project);
        $language = $this->language($request);

        return response()->json(['data' => $this->project($project, $this->projectTexts([$project], $language)) + [
            'terms' => $this->content->memberText('rental.terms', $language),
            'registration_tutorial_slug' => $this->registrationTutorial($project),
        ]]);
    }

    private function registrationTutorial(RentalProject $project): ?string
    {
        $configured = $project->registrationTutorial()
            ->where('published', true)->where('type', HelpArticle::REGISTRATION_TUTORIAL)->value('slug');
        if ($configured !== null) {
            return $configured;
        }

        $name = strtolower($project->name);
        $slug = match (true) {
            str_contains($name, 'claude') => 'claude-registration',
            str_contains($name, 'chatgpt'), str_contains($name, 'chat gpt') => 'chatgpt-registration',
            str_contains($name, 'gemini') => 'gemini-registration',
            default => null,
        };

        return $slug === null ? null : HelpArticle::query()
            ->where('published', true)->where('type', HelpArticle::REGISTRATION_TUTORIAL)->where('slug', $slug)->value('slug');
    }

    public function apply(Request $request, RentalWorkflow $workflow): JsonResponse
    {
        $data = $request->validate([
            'project_id' => ['required', 'integer', 'min:1'],
            'daily_cents' => ['required', 'integer', 'min:1'],
            'days' => ['required', 'integer', 'between:1,3650'],
            'terms_version' => ['required', 'integer', 'min:0'],
            'terms_accepted' => ['required', 'accepted'],
            'mailbox_submission' => ['sometimes', 'boolean'],
            'account_data' => ['present', 'array', 'max:50'],
        ]);
        $language = $this->language($request);
        $record = $workflow->apply($request->user(), $data, $language, $request->ip())->load('rentalProject:id,icon_url');
        if ($record->mailbox_provider) {
            \App\Jobs\ReviewRentalMailbox::dispatch($record->id);
            $record->refresh()->load('rentalProject:id,icon_url');
        }

        return response()->json(['data' => $this->rentalRecord($record, $language)], 201);
    }

    public function rentals(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in([...array_keys(RentalApplication::STATUSES), 'paused'])],
            'order_no' => ['sometimes', 'nullable', 'string', 'max:16'],
            'date_from' => ['required_with:date_to', 'nullable', 'date_format:Y-m-d'],
            'date_to' => ['required_with:date_from', 'nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            ...$this->pageRules(),
        ]);
        $language = $this->language($request);
        $query = RentalApplication::query()->where('user_id', $request->user()->id)
            ->when($filters['order_no'] ?? null, fn (Builder $query, string $number) => $query->where('order_no', $number));
        if (isset($filters['date_from'], $filters['date_to'])) {
            $query->where('created_at', '>=', BusinessCalendar::dayStart($filters['date_from']))
                ->where('created_at', '<', BusinessCalendar::dayStart($filters['date_to'])->addDay());
        }
        $totals = (clone $query)->selectRaw('status, COUNT(*) AS order_count, SUM(CASE WHEN commission_paused_at IS NOT NULL THEN 1 ELSE 0 END) AS paused_count, SUM(CASE WHEN commission_paused_at IS NULL THEN daily_cents ELSE 0 END) AS daily_cents, SUM(received_cents) AS received_cents')
            ->groupBy('status')->toBase()->get()->keyBy('status');
        $counts = array_fill_keys(array_keys(RentalApplication::STATUSES), 0);
        foreach ($totals as $state => $total) {
            $counts[$state] = (int) $total->order_count;
        }
        $counts['paused'] = (int) ($totals->get('active')->paused_count ?? 0);
        $counts['active'] -= $counts['paused'];
        $query->when($filters['status'] ?? null, fn (Builder $q, string $status) => match ($status) {
            'paused' => $q->where('status', 'active')->whereNotNull('commission_paused_at'),
            'active' => $q->where('status', 'active')->whereNull('commission_paused_at'),
            default => $q->where('status', $status),
        })
            ->with('rentalProject:id,icon_url')
            ->latest('id');

        return $this->page($query, $filters, fn (RentalApplication $record) => $this->rentalRecord($record, $language), [
            'status_counts' => $counts,
            'active_daily_cents' => (int) ($totals->get('active')->daily_cents ?? 0),
            'received_cents' => $totals->sum(fn (object $total) => (int) $total->received_cents),
        ]);
    }

    public function rental(Request $request, int $application): JsonResponse
    {
        $record = RentalApplication::query()->with('rentalProject:id,icon_url')
            ->where('user_id', $request->user()->id)->findOrFail($application);

        return response()->json(['data' => $this->rentalRecord($record, $this->language($request))]);
    }

    private function projectTexts(iterable $projects, string $language): array
    {
        $fallbacks = [];
        foreach ($projects as $project) {
            $prefix = $project->getTable().'.'.$project->id;
            $fallbacks[$prefix.'.name'] = $project->name;
            if ($project instanceof RentalProject) {
                $fallbacks[$prefix.'.description'] = $project->description ?? '';
                foreach ($project->application_fields as $field) {
                    $fallbacks[$prefix.'.fields.'.$field['key']] = $field['label'];
                }
            }
        }

        return $this->content->memberTexts($fallbacks, $language);
    }

    private function projectSummary(RentalProject $project, array $texts): array
    {
        $description = $texts[$project->getTable().'.'.$project->id.'.description'];

        return [
            'id' => $project->id,
            'name' => $texts[$project->getTable().'.'.$project->id.'.name'],
            'description' => array_replace($description, HelpArticle::displayBody($description['text'] ?? '')),
            'icon_url' => $project->icon_url,
            'is_open' => $project->is_open,
            ...$project->quote(),
        ];
    }

    private function project(RentalProject $project, array $texts): array
    {
        $prefix = $project->getTable().'.'.$project->id;

        return [
            ...$this->projectSummary($project, $texts),
            'mailbox_application' => filled($project->official_mail_domain),
            'outlook_authorization' => app(\App\Services\RentalOutlook::class)->configured(),
            ...($project instanceof RentalProject ? ['application_fields' => array_map(function (array $field) use ($texts, $prefix): array {
                $label = $texts[$prefix.'.fields.'.$field['key']];
                $field['label'] = $label['text'];
                $field['label_content'] = $label;

                return $field;
            }, $project->application_fields)] : []),
        ];
    }

    private function rentalRecord(RentalApplication $record, string $language): array
    {
        return [
            'id' => $record->id,
            'order_no' => $record->order_no,
            'project_id' => $record->rental_project_id,
            'name' => $this->recordName('rental_projects', $record->rental_project_id, $record->project_name, $language),
            'icon_url' => $record->icon_url,
            'status' => $record->status,
            'review_reason' => $record->review_reason,
            'cost_cents' => $record->cost_cents,
            'daily_cents' => $record->daily_cents,
            'days' => $record->days,
            'paid_days' => $record->paid_days,
            'processed_days' => $record->processedPayoutDays(),
            'skipped_days' => count($record->skipped_payout_days ?? []),
            'commission_paused' => $record->commission_paused_at !== null,
            'received_cents' => $record->received_cents,
            'expires_at' => $record->expires_at?->toISOString(),
            'created_at' => $record->created_at->toISOString(),
        ];
    }


    private function recordName(string $table, int $id, string $snapshot, string $language): array
    {
        $content = $this->content->memberText("$table.$id.name", $language, $snapshot);

        return $content['source_text'] === $snapshot ? $content : $this->content->memberText('', $language, $snapshot);
    }

    private function language(Request $request): string
    {
        return $this->content->language($request->validate(['language' => ['nullable', 'string', 'max:24']])['language'] ?? null);
    }

    private function pageRules(): array
    {
        return ['page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'between:1,100']];
    }

    private function page(Builder $query, array $filters, callable $serialize, array $meta = []): JsonResponse
    {
        $page = $query->paginate($filters['per_page'] ?? 20);

        return response()->json([
            'data' => $page->getCollection()->map($serialize),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()] + $meta,
        ]);
    }
}
