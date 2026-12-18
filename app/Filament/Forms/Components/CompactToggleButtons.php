<?php

namespace App\Filament\Forms\Components;

use Filament\Forms\Components\ToggleButtons;
use Filament\Support\View\ComponentAttributeBag;

final class CompactToggleButtons extends ToggleButtons
{
    public function toEmbeddedHtml(): string
    {
        $id = $this->getId();
        $statePath = $this->getStatePath();
        $wireModelAttribute = $this->applyStateBindingModifiers('wire:model');
        $state = $this->getRawState();
        $state = is_scalar($state) ? (string) $state : null;
        $containerAttributes = $this->getExtraAttributeBag()
            ->merge([
                'aria-describedby' => $this->getAccessibilityAttributes()['aria-describedby'] ?? null,
                'aria-invalid' => $this->getAccessibilityAttributes()['aria-invalid'] ?? null,
                'aria-labelledby' => filled($this->getLabel()) ? e("{$id}-label") : null,
                'role' => 'group',
            ], escape: false)
            ->class(['fi-fo-toggle-buttons', 'fi-inline']);

        ob_start(); ?>
        <div <?= $containerAttributes->toHtml() ?>>
            <?php foreach ($this->getOptions() as $value => $label) {
                $value = (string) $value;
                $selected = $state === $value;
                $disabled = $this->isDisabled() || $this->isOptionDisabled($value, $label);
                $inputAttributes = $this->getExtraInputAttributeBag()
                    ->merge([
                        'aria-label' => trim(strip_tags((string) $label)),
                        'checked' => $selected,
                        'disabled' => $disabled,
                        'id' => "{$id}-{$value}",
                        'name' => $id,
                        'type' => 'radio',
                        'value' => $value,
                        $wireModelAttribute => $statePath,
                    ], escape: false)
                    ->class(['sr-only']);
                $buttonAttributes = (new ComponentAttributeBag)
                    ->merge([
                        'aria-pressed' => $selected ? 'true' : 'false',
                        'for' => "{$id}-{$value}",
                    ], escape: false)
                    ->class([
                        'fi-btn',
                        'fi-size-md',
                        'fi-color',
                        'fi-color-primary',
                        'fi-bg-color-400',
                        'hover:fi-bg-color-300',
                        'dark:fi-bg-color-600',
                        'dark:hover:fi-bg-color-500',
                        'fi-text-color-900',
                        'hover:fi-text-color-800',
                        'dark:fi-text-color-950',
                        'dark:hover:fi-text-color-950',
                        'fi-disabled' => $disabled,
                    ]);
                ?>
                <div class="fi-fo-toggle-buttons-btn-ctn">
                    <input <?= $inputAttributes->toHtml() ?> />
                    <label <?= $buttonAttributes->toHtml() ?>><?= e($label) ?></label>
                </div>
            <?php } ?>
        </div>
        <?php
        $html = ob_get_clean();

        if ($this->hasValidationError()) {
            return $this->wrapEmbeddedHtml($html, extraWrapperAttributes: ['class' => 'fi-fo-toggle-buttons-wrp', 'tabindex' => '-1'], labelTag: 'div');
        }

        $wrapperAttributes = $this->getExtraFieldWrapperAttributesBag()->class(['fi-fo-field']);
        $label = $this->getLabel();
        $labelHtml = filled($label)
            ? '<div id="' . e("{$id}-label") . '" class="fi-fo-field-label">' . e($label) . '</div>'
            : '';

        return '<div data-field-wrapper ' . $wrapperAttributes->toHtml() . '>' . $labelHtml . $html . '</div>';
    }
}
