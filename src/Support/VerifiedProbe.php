<?php

declare(strict_types=1);

namespace Botect\Support;

use stdClass;

final class VerifiedProbe
{
    public const MAX_BYTES = 16384;

    public static function valid(mixed $probe): bool
    {
        if (! $probe instanceof stdClass) {
            return false;
        }
        $extended = property_exists($probe, 'check_form') || property_exists($probe, 'check_snapshot');
        if (count((array) $probe) !== ($extended ? 11 : 9)
            || ! is_string($probe->collector_version ?? null) || ! preg_match('/^[0-9]{1,3}(?:\.[0-9]{1,3}){2}$/D', $probe->collector_version)
            || ! is_array($probe->languages ?? null) || count($probe->languages) > 8) {
            return false;
        }
        foreach (['js_passed', 'webdriver', 'headless_ua', 'headless', 'zero_viewport', 'missing_plugins', 'navigator_anomaly'] as $flag) {
            if (! is_bool($probe->$flag ?? null)) {
                return false;
            }
        }
        foreach ($probe->languages as $language) {
            if (! is_string($language) || $language === '' || preg_match('/\A.{1,64}\z/us', $language) !== 1
                || ($extended && (trim($language) === '' || preg_match('/[^\s@]+@[^\s@.]+(?:\.[^\s@.]+)+/u', $language)))) {
                return false;
            }
        }

        return ! $extended || (self::form($probe->check_form ?? null)
            && self::snapshot($probe->check_snapshot ?? null, $probe->collector_version));
    }

    private static function form(mixed $form): bool
    {
        if (! $form instanceof stdClass || ! CheckEvent::valid($form->event ?? null, $form->custom_name ?? null)
            || count((array) $form) !== ($form->event === 'custom' ? 9 : 8)
            || ! self::bounded($form->observed_ms ?? null, 3600000)
            || ! property_exists($form, 'first_interaction_ms')) {
            return false;
        }
        $interacted = false;
        foreach (['focus', 'input', 'change', 'pointerdown', 'keydown'] as $field) {
            if (! self::bounded($form->$field ?? null, 10000)) {
                return false;
            }
            $interacted = $interacted || $form->$field > 0;
        }

        return $interacted ? self::bounded($form->first_interaction_ms, $form->observed_ms) : $form->first_interaction_ms === null;
    }

    private static function snapshot(mixed $snapshot, string $version): bool
    {
        if (! $snapshot instanceof stdClass || count((array) $snapshot) !== count(EventBatch::NUMBERS) + 2
            || ($snapshot->collector_version ?? null) !== $version
            || ! is_array($snapshot->pointer_types ?? null) || count($snapshot->pointer_types) > 3) {
            return false;
        }
        foreach ($snapshot->pointer_types as $type) {
            if (! in_array($type, ['mouse', 'touch', 'pen'], true)) {
                return false;
            }
        }
        foreach (EventBatch::NUMBERS as $name => $max) {
            if (! property_exists($snapshot, $name)) {
                return false;
            }
            $value = $snapshot->$name;
            if ($value === null && in_array($name, ['mouse_entropy', 'first_input_delay_ms', 'time_to_first_input_ms'], true)) {
                continue;
            }
            if ($name === 'mouse_entropy' && is_float($value) && $value >= 0 && $value <= 1) {
                continue;
            }
            if (! self::bounded($value, $max)) {
                return false;
            }
        }

        return true;
    }

    private static function bounded(mixed $value, int $max): bool
    {
        return is_int($value) && $value >= 0 && $value <= $max;
    }
}
