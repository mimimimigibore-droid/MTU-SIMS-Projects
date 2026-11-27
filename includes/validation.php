<?php
declare(strict_types=1);

/**
 * Small declarative validator.
 *
 *   $clean = validate($data, [
 *       'email'    => 'required|email|max:150',
 *       'semester' => 'required|integer|min:1|max:4',
 *       'gender'   => 'required|in:male,female,other',
 *   ]);
 *
 * Rules are evaluated left to right and the first failure is reported per
 * field. Only fields listed in $rules are returned, which keeps stray input
 * out of the database.
 */

final class ValidationException extends RuntimeException
{
    public array $errors;

    public function __construct(array $errors, string $message = 'Please correct the highlighted fields.')
    {
        parent::__construct($message);
        $this->errors = $errors;
    }
}

function validate(array $data, array $rules): array
{
    $clean = [];
    $errors = [];

    foreach ($rules as $field => $ruleString) {
        $parts = explode('|', $ruleString);
        $required = in_array('required', $parts, true);
        $value = $data[$field] ?? null;
        $empty = $value === null || (is_string($value) && trim($value) === '');

        if ($empty) {
            if ($required) {
                $errors[$field] = field_label($field) . ' is required.';
            } else {
                $clean[$field] = null;
            }
            continue;
        }

        if (is_string($value)) {
            $value = trim($value);
        }

        foreach ($parts as $rule) {
            if ($rule === '' || $rule === 'required' || $rule === 'nullable') {
                continue;
            }

            $segments = explode(':', $rule, 2);
            $name = $segments[0];
            $param = $segments[1] ?? null;
            $message = null;

            switch ($name) {
                case 'string':
                    if (!is_scalar($value)) {
                        $message = field_label($field) . ' must be text.';
                    } else {
                        $value = trim((string) $value);
                    }
                    break;

                case 'email':
                    if (!filter_var((string) $value, FILTER_VALIDATE_EMAIL)) {
                        $message = field_label($field) . ' must be a valid email address.';
                    }
                    break;

                case 'integer':
                case 'int':
                    if (filter_var($value, FILTER_VALIDATE_INT) === false) {
                        $message = field_label($field) . ' must be a whole number.';
                    } else {
                        $value = (int) $value;
                    }
                    break;

                case 'numeric':
                    if (!is_numeric($value)) {
                        $message = field_label($field) . ' must be a number.';
                    } else {
                        $value = (float) $value;
                    }
                    break;

                case 'bool':
                    $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                    if ($parsed === null) {
                        $message = field_label($field) . ' must be true or false.';
                    } else {
                        $value = $parsed;
                    }
                    break;

                case 'date':
                    $date = DateTime::createFromFormat('Y-m-d', (string) $value);
                    if (!$date || $date->format('Y-m-d') !== (string) $value) {
                        $message = field_label($field) . ' must be a date in YYYY-MM-DD format.';
                    }
                    break;

                case 'past':
                    $timestamp = strtotime((string) $value);
                    if ($timestamp === false || $timestamp >= strtotime('today')) {
                        $message = field_label($field) . ' must be in the past.';
                    }
                    break;

                case 'min':
                    if (!field_size_at_least($value, (float) $param)) {
                        $message = field_label($field) . ' must be at least ' . $param . '.';
                    }
                    break;

                case 'max':
                    if (!field_size_at_most($value, (float) $param)) {
                        $message = field_label($field) . ' may not be greater than ' . $param . '.';
                    }
                    break;

                case 'in':
                    $allowed = explode(',', (string) $param);
                    if (!in_array((string) $value, $allowed, true)) {
                        $message = field_label($field) . ' must be one of: ' . implode(', ', $allowed) . '.';
                    }
                    break;

                case 'regex':
                    if (!is_string($param) || @preg_match($param, (string) $value) !== 1) {
                        $message = field_label($field) . ' has an invalid format.';
                    }
                    break;

                default:
                    break;
            }

            if ($message !== null) {
                $errors[$field] = $message;
                continue 2;
            }
        }

        if (!isset($errors[$field])) {
            $clean[$field] = $value;
        }
    }

    if ($errors !== []) {
        throw new ValidationException($errors);
    }

    return $clean;
}

function field_label(string $field): string
{
    return ucwords(str_replace(['_', '-'], ' ', $field));
}

function field_size_at_least(mixed $value, float $minimum): bool
{
    if (is_int($value) || is_float($value)) {
        return $value >= $minimum;
    }

    return mb_strlen((string) $value) >= $minimum;
}

function field_size_at_most(mixed $value, float $maximum): bool
{
    if (is_int($value) || is_float($value)) {
        return $value <= $maximum;
    }

    return mb_strlen((string) $value) <= $maximum;
}

/**
 * Map camelCase form keys ("firstName", "needAccommodation") onto the snake_case
 * keys used by the services layer.
 */
function normalize_keys(array $data, array $map): array
{
    foreach ($map as $source => $target) {
        if (array_key_exists($source, $data) && !array_key_exists($target, $data)) {
            $data[$target] = $data[$source];
        }
    }

    return $data;
}
