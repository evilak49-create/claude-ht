<?php

namespace App\Http\Controllers;

use App\Models\HelpArticle;
use App\Models\InvestmentOrder;
use App\Models\InvestmentProject;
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
            ->where('is_open', false)
            ->where('show_on_home', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
        $names = $projects->mapWithKeys(fn (RentalProject $project) => ["rental_projects.{$project->id}.name" => $project->name]);
        $texts = $this->content->texts($names->all(), $this->language($request));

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
            'terms' => $this->content->text('rental.terms', $language),
            'registration_tutorial_slug' => $project->registrationTutorial()
                ->where('published', true)->where('type', HelpArticle::REGISTRATION_TUTORIAL)->value('slug'),
        ]]);
    }

    public function apply(Request $request, RentalWorkflow $workflow): JsonResponse
    {
        $data = $request->validate([
            'project_id' => ['required', 'integer', 'min:1'],
            'daily_cents' => ['required', 'integer', 'min:1'],
            'days' => ['required', 'integer', 'between:1,3650'],
            'terms_version' => ['required', 'integer', 'min:0'],
            'terms_accepted' => ['required', 'accepted'],
            'account_data' => ['present', 'array', 'max:50'],
        ]);
        $language = $this->language($request);
        $record = $workflow->apply($request->user(), $data, $language)->load('rentalProject:id,icon_url');

        return response()->json(['data' => $this->rentalRecord($record, $language)], 201);
    }

    public function rentals(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(RentalApplication::STATUSES))],
            'date_from' => ['required_with:date_to', 'nullable', 'date_format:Y-m-d'],
            'date_to' => ['required_with:date_from', 'nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            ...$this->pageRules(),
        ]);
        $language = $this->language($request);
        $query = RentalApplication::query()->where('user_id', $request->user()->id);
        if (isset($filters['date_from'], $filters['date_to'])) {
            $query->where('created_at', '>=', BusinessCalendar::dayStart($filters['date_from']))
                ->where('created_at', '<', BusinessCalendar::dayStart($filters['date_to'])->addDay());
        }
        $totals = (clone $query)->selectRaw('status, COUNT(*) AS order_count, SUM(daily_cents) AS daily_cents, SUM(received_cents) AS received_cents')
            ->groupBy('status')->toBase()->get()->keyBy('status');
        $counts = array_fill_keys(array_keys(RentalApplication::STATUSES), 0);
        foreach ($totals as $state => $total) {
            $counts[$state] = (int) $total->order_count;
        }
        $query->when($filters['status'] ?? null, fn (Builder $q, string $status) => $q->where('status', $status))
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

    public function investmentProjects(Request $request): JsonResponse
    {
        $projects = InvestmentProject::query()->orderBy('sort_order')->orderBy('id')->get();
        $texts = $this->projectTexts($projects, $this->language($request));

        return response()->json(['data' => $projects->map(fn (InvestmentProject $project) => $this->project($project, $texts))]);
    }

    public function investmentProject(Request $request, int $project): JsonResponse
    {
        $project = InvestmentProject::query()->findOrFail($project);

        return response()->json(['data' => $this->project($project, $this->projectTexts([$project], $this->language($request)))]);
    }

    public function invest(Request $request, RentalWorkflow $workflow): JsonResponse
    {
        $data = $request->validate([
            'project_id' => ['required', 'integer', 'min:1'],
            'price_cents' => ['required', 'integer', 'min:1'],
            'daily_cents' => ['required', 'integer', 'min:1'],
            'days' => ['required', 'integer', 'between:1,3650'],
            'shares' => ['required', 'integer', 'between:1,1000000'],
        ]);
        $language = $this->language($request);
        $order = $workflow->invest($request->user(), $data);

        return response()->json(['data' => $this->investmentRecord($order, $language) + [
            'balance_cents' => $request->user()->fresh()->balance_cents,
        ]], 201);
    }

    public function investments(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(InvestmentOrder::STATUSES))],
            'all_dates' => ['sometimes', 'boolean'],
            'date_from' => ['required_with:date_to', 'nullable', 'date_format:Y-m-d'],
            'date_to' => ['required_with:date_from', 'nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            ...$this->pageRules(),
        ]);
        $language = $this->language($request);
        $query = InvestmentOrder::query()->where('user_id', $request->user()->id);
        if (isset($filters['date_from']) || ! ($filters['all_dates'] ?? false)) {
            $start = BusinessCalendar::dayStart($filters['date_from'] ?? null);
            $end = BusinessCalendar::dayStart($filters['date_to'] ?? null)->addDay();
            $query->where('created_at', '>=', $start)->where('created_at', '<', $end);
        }
        $totals = (clone $query)->selectRaw('status, COUNT(*) AS order_count, SUM(received_cents) AS received_cents')
            ->groupBy('status')->toBase()->get()->keyBy('status');
        $counts = array_fill_keys(array_keys(InvestmentOrder::STATUSES), 0);
        foreach ($totals as $state => $total) {
            $counts[$state] = (int) $total->order_count;
        }
        $query->when($filters['status'] ?? null, fn (Builder $q, string $status) => $q->where('status', $status))
            ->latest('id');

        return $this->page($query, $filters, fn (InvestmentOrder $record) => $this->investmentRecord($record, $language), [
            'status_counts' => $counts,
            'received_cents' => $totals->sum(fn (object $total) => (int) $total->received_cents),
        ]);
    }

    public function investment(Request $request, int $order): JsonResponse
    {
        $record = InvestmentOrder::query()->where('user_id', $request->user()->id)->findOrFail($order);

        return response()->json(['data' => $this->investmentRecord($record, $this->language($request))]);
    }

    private function projectTexts(iterable $projects, string $language): array
    {
        $fallbacks = [];
        foreach ($projects as $project) {
            $prefix = $project->getTable().'.'.$project->id;
            $fallbacks[$prefix.'.name'] = $project->name;
            if ($project instanceof RentalProject) {
                foreach ($project->application_fields as $field) {
                    $fallbacks[$prefix.'.fields.'.$field['key']] = $field['label'];
                }
            }
        }

        return $this->content->texts($fallbacks, $language);
    }

    private function projectSummary(RentalProject|InvestmentProject $project, array $texts): array
    {
        return [
            'id' => $project->id,
            'name' => $texts[$project->getTable().'.'.$project->id.'.name'],
            'icon_url' => $project->icon_url,
            'is_open' => $project->is_open,
            ...$project->quote(),
        ];
    }

    private function project(RentalProject|InvestmentProject $project, array $texts): array
    {
        $prefix = $project->getTable().'.'.$project->id;

        return [
            ...$this->projectSummary($project, $texts),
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
            'project_id' => $record->rental_project_id,
            'name' => $this->recordName('rental_projects', $record->rental_project_id, $record->project_name, $language),
            'icon_url' => $record->rentalProject?->icon_url,
            'status' => $record->status,
            'review_reason' => $record->review_reason,
            'cost_cents' => $record->cost_cents,
            'daily_cents' => $record->daily_cents,
            'days' => $record->days,
            'paid_days' => $record->paid_days,
            'received_cents' => $record->received_cents,
            'expires_at' => $record->expires_at?->toISOString(),
            'created_at' => $record->created_at->toISOString(),
        ];
    }

    private function investmentRecord(InvestmentOrder $record, string $language): array
    {
        $end = match ($record->status) {
            'completed' => $record->completed_at,
            'active' => $record->next_payout_at?->addDays(max(0, $record->days - $record->paid_days - 1)),
            default => null,
        };

        return [
            'id' => $record->id,
            'project_id' => $record->investment_project_id,
            'name' => $this->recordName('investment_projects', $record->investment_project_id, $record->project_name, $language),
            'icon_url' => $record->icon_url,
            'status' => $record->status,
            'exception_reason' => $record->exception_reason,
            'price_cents' => $record->price_cents,
            'daily_cents' => $record->daily_cents,
            'shares' => $record->shares,
            'days' => $record->days,
            'paid_days' => $record->paid_days,
            'received_cents' => $record->received_cents,
            'end_at' => $end?->toISOString(),
            'created_at' => $record->created_at->toISOString(),
        ];
    }

    private function recordName(string $table, int $id, string $snapshot, string $language): array
    {
        $content = $this->content->text("$table.$id.name", $language, $snapshot);

        return $content['source_text'] === $snapshot ? $content : $this->content->text('', $language, $snapshot);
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
