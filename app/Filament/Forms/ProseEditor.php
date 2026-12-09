<?php

namespace App\Filament\Forms;

use App\Models\HelpArticle;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\RichContentRenderer;

class ProseEditor
{
    public static function plain(string $name, int $maxLength): RichEditor
    {
        return RichEditor::make($name)
            ->toolbarButtons([['bold', 'italic'], ['bulletList', 'orderedList'], ['undo', 'redo']])
            ->helperText('保存为纯文字，保留换行。')
            ->maxLength($maxLength)
            ->formatStateUsing(fn (?string $state): ?string => blank($state) ? null : '<p>'.nl2br(e(self::toPlain($state)), false).'</p>')
            ->mutateStateForValidationUsing(self::toPlain(...))
            ->dehydrateStateUsing(self::toPlain(...));
    }

    private static function toPlain(string|array|null $state): ?string
    {
        if (is_array($state)) {
            $state = RichContentRenderer::make($state)->toHtml();
        }

        if ($state === null || ! preg_match('~^\s*<[a-z][a-z0-9]*(?:\s|>|/)~i', $state)) {
            return $state;
        }

        $html = HelpArticle::bodyHtml($state);
        $html = preg_replace('~<br\s*/?>|</(?:p|div|li|blockquote|h[1-6])>~i', "\n", $html);

        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
