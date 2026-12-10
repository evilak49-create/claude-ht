<?php

namespace App\Http\Controllers;

use App\Models\HelpArticle;
use App\Models\RentalProject;
use App\Models\ShopItem;
use App\Services\ContentCatalog;
use App\Services\ShopWorkflow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MemberShopController extends Controller
{
    public function __construct(private readonly ContentCatalog $content, private readonly ShopWorkflow $shop) {}

    public function products(Request $request): JsonResponse
    {
        $language = $this->language($request);
        $products = RentalProject::query()->where('is_open', true)->where('sale_price_cents', '>', 0)
            ->whereNotNull('pickup_fee_cents')->orderBy('sort_order')->orderBy('id')->get();

        return response()->json(['data' => $products->map(function (RentalProject $project) use ($language): array {
            $localized = $this->content->memberText("rental_projects.{$project->id}.description", $language, $project->description ?? '')['text'];
            $description = HelpArticle::displayBody($localized ?? '');

            return [
                'id' => $project->id,
                'name' => $this->content->memberText("rental_projects.{$project->id}.name", $language, $project->name)['text']
                    ?? $this->content->interfaceText('rental.genericAccount', $language, 'Rental account'),
                'description' => $description['text'],
                'description_html' => $description['html'],
                'icon_url' => $project->icon_url ? url($project->icon_url) : null,
                'unit_price_cents' => $project->sale_price_cents, 'pickup_fee_cents' => $project->pickup_fee_cents,
                'can_rent' => $project->allowsShopRental(),
            ];
        })]);
    }

    public function buy(Request $request): JsonResponse
    {
        $order = $this->shop->purchase($request->user(), $request->validate([
            'project_id' => ['required', 'integer', 'min:1'], 'quantity' => ['required', 'integer', 'between:1,'.ShopWorkflow::MAX_QUANTITY],
            'unit_price_cents' => ['required', 'integer', 'between:1,100000000000'], 'pickup_fee_cents' => ['required', 'integer', 'between:0,100000000000'],
        ]));

        return response()->json(['data' => ['order_id' => $order->id, 'order_no' => $order->order_no, 'item_ids' => $order->items->modelKeys(),
            'can_rent' => $order->rentalProject->allowsShopRental(),
            'balance_cents' => $request->user()->fresh()->balance_cents]], 201);
    }

    public function records(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in(array_keys(ShopItem::STATES))],
            'page' => ['sometimes', 'integer', 'min:1'],
            'order_no' => ['sometimes', 'nullable', 'string', 'max:16'],
        ]);
        $query = ShopItem::query()->whereHas('shopOrder', fn ($q) => $q->where('user_id', $request->user()->id))
            ->with(['shopOrder.rentalProject', 'rentalApplication'])
            ->when($filters['order_no'] ?? null, fn ($query, string $number) => $query->where(
                fn ($items) => $items->where('order_no', $number)->orWhereRelation('shopOrder', 'order_no', $number)
            ));
        $status = $filters['status'] ?? null;
        match ($status) {
            'owned' => $query->where('state', 'owned')->whereHas('shopOrder', fn ($q) => $q->where('action_deadline', '>', now())),
            'expired' => $query->where('state', 'owned')->whereHas('shopOrder', fn ($q) => $q->where('action_deadline', '<=', now())),
            'rented' => $query->where('state', 'rented')->whereHas('rentalApplication', fn ($q) => $q->where('status', 'active')),
            'rental_ended' => $query->where('state', 'rented')->whereHas('rentalApplication', fn ($q) => $q->whereIn('status', ['expired', 'cancelled'])),
            'awaiting_delivery', 'delivered', 'cancelled' => $query->where('state', $status),
            default => null,
        };
        $items = $query->latest('id')->paginate(20);
        $language = $this->language($request);

        return response()->json(['data' => $items->getCollection()->map(fn (ShopItem $item) => $this->item($item, $language)),
            'meta' => ['last_page' => $items->lastPage(), 'page' => $items->currentPage()]])->header('Cache-Control', 'no-store');
    }

    public function record(Request $request, int $item): JsonResponse
    {
        $language = $this->language($request);
        $record = $this->shop->findItem($request->user(), $item);
        $data = $this->item($record, $language);
        $project = $record->shopOrder->rentalProject;
        $fields = $project->application_fields ?? [];
        $labels = $this->content->memberTexts(collect($fields)->mapWithKeys(fn (array $field) => [
            "rental_projects.{$project->id}.fields.{$field['key']}" => $field['label'],
        ])->all(), $language);
        $data['fields'] = array_map(fn (array $field) => ['key' => $field['key'],
            'label' => $labels["rental_projects.{$project->id}.fields.{$field['key']}"]['text']], $fields);
        $data['terms'] = $this->content->memberText('rental.terms', $language);

        return response()->json(['data' => $data])->header('Cache-Control', 'no-store');
    }

    public function rent(Request $request, int $item): JsonResponse
    {
        $result = $this->shop->rent($request->user(), $item, $request->validate([
            'daily_cents' => ['required', 'integer', 'min:1'], 'days' => ['required', 'integer', 'between:1,3650'],
            'terms_version' => ['required', 'integer', 'min:1'], 'terms_accepted' => ['accepted', 'required'],
        ]), $this->language($request), $request->ip());

        return response()->json(['data' => ['rental_id' => $result->rental_application_id, 'order_no' => $result->rentalApplication->order_no]], 201);
    }

    public function pickup(Request $request, int $item): JsonResponse
    {
        $this->shop->requestPickup($request->user(), $item);

        return response()->json(['data' => ['balance_cents' => $request->user()->fresh()->balance_cents]]);
    }

    public function delivery(Request $request, int $item): JsonResponse
    {
        $item = $this->shop->findItem($request->user(), $item);
        abort_unless($item->state === 'delivered', 404);

        $data = ['details' => $item->delivery_details];
        $credentials = json_decode($item->delivery_details ?? '', true);
        if (is_array($credentials) && isset($credentials['email'], $credentials['app_password'])) {
            $data = ['email' => $credentials['email'], 'app_password' => $credentials['app_password'],
                'notes' => $credentials['notes'] ?? null, 'details' => implode("\n", array_filter([
                '邮箱账号：'.$credentials['email'], '应用密码：'.$credentials['app_password'],
                blank($credentials['notes'] ?? null) ? null : '补充说明：'.$credentials['notes'],
            ]))];
        } elseif (preg_match('/\A账号：([^\r\n]+)\R密码：([^\r\n]+)(?:\R补充说明：([\s\S]*))?\z/u', $data['details'] ?? '', $legacy)) {
            $data += ['email' => $legacy[1], 'app_password' => $legacy[2], 'notes' => $legacy[3] ?? null];
        }

        return response()->json(['data' => $data])->header('Cache-Control', 'no-store');
    }

    private function item(ShopItem $item, string $language): array
    {
        $order = $item->shopOrder;
        $project = $order->rentalProject;
        $status = $item->status();
        $name = $this->content->memberText("rental_projects.{$project->id}.name", $language, $order->project_name);
        if ($name['source_text'] !== $order->project_name) {
            $name = $this->content->memberText('', $language, $order->project_name);
        }

        return [
            'id' => $item->id, 'order_no' => $item->order_no, 'order_id' => $order->id, 'purchase_order_no' => $order->order_no,
            'status' => $status, 'can_rent' => $status === 'owned' && $project->allowsShopRental(), 'unit_price_cents' => $order->unit_price_cents,
            'pickup_fee_cents' => $order->pickup_fee_cents, 'icon_url' => $order->icon_url ? url($order->icon_url) : null,
            'name' => $name['text'] ?? $this->content->interfaceText('rental.genericAccount', $language, 'Rental account'),
            'daily_cents' => $item->rentalApplication?->daily_cents ?? $project->daily_cents,
            'days' => $item->rentalApplication?->days ?? $project->days,
            'purchased_at' => $order->created_at->toISOString(), 'action_deadline' => $order->action_deadline->toISOString(),
            'rental_id' => $item->rental_application_id,
        ];
    }

    private function language(Request $request): string
    {
        $language = $request->validate(['language' => ['sometimes', 'string', 'max:16']]);

        return $this->content->language($language['language'] ?? null);
    }
}
