<?php

namespace App\Support;

class AdminWorkspace
{
    private const ICONS = [
        '数据概览' => 'heroicon-o-squares-2x2',
        '会员管理' => 'heroicon-o-users',
        '出租管理' => 'heroicon-o-briefcase',
        '推广管理' => 'heroicon-o-megaphone',
        '活动管理' => 'heroicon-o-gift',
        '资金管理' => 'heroicon-o-banknotes',
        '内容管理' => 'heroicon-o-document-text',
        '客服管理' => 'heroicon-o-chat-bubble-left-right',
        '系统管理' => 'heroicon-o-cog-6-tooth',
    ];

    public static function groupIcons(): array
    {
        return array_slice(self::ICONS, 1, preserve_keys: true);
    }

    public function navigation(): array
    {
        $groups = [];
        foreach (filament()->getNavigation() as $group) {
            $label = blank($group->getLabel()) ? '数据概览' : (string) $group->getLabel();
            $items = $this->links($group->getItems());
            if ($items === []) {
                continue;
            }
            $groups[] = [
                'label' => $label,
                'icon' => self::ICONS[$label] ?? 'heroicon-o-folder',
                'items' => $items,
                'active' => (bool) array_filter($items, fn (array $item) => $item['active']),
            ];
        }

        $active = collect($groups)->firstWhere('active', true) ?? ($groups[0] ?? null);

        return [
            'groups' => $groups,
            'active' => $active,
            'page' => $active ? collect($active['items'])->firstWhere('active', true) : null,
            'home' => $groups[0]['items'][0]['url'] ?? filament()->getHomeUrl() ?? url('/admin'),
        ];
    }

    private function links(iterable $items, int $depth = 0): array
    {
        $links = [];
        foreach ($items as $item) {
            $url = $item->getUrl();
            if ($url) {
                $links[] = [
                    'label' => (string) $item->getLabel(),
                    'url' => $url,
                    'icon' => $item->getIcon(),
                    'active' => $item->isActive(),
                    'depth' => $depth,
                    'newTab' => $item->shouldOpenUrlInNewTab(),
                ];
            }
            if ($children = $item->getChildItems()) {
                array_push($links, ...$this->links($children, $url ? $depth + 1 : $depth));
            }
        }

        return $links;
    }
}
