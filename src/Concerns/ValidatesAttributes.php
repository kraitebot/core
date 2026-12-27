<?php

declare(strict_types=1);

namespace Kraite\Core\Concerns;

use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Kraite\Core\Support\ApiLogSanitizer;

trait ValidatesAttributes
{
    public function validate($data, $rules)
    {
        $validator = Validator::make($data, $rules);

        if ($validator->fails()) {
            $errors = $validator->errors();
            $failedRules = $validator->failed();
            $message = 'Arguments validation failed.';

            foreach ($failedRules as $field => $failures) {
                foreach ($failures as $rule => $details) {
                    $value = $this->describeValue((string) $field, $data[$field] ?? 'undefined');
                    $ruleDetails = is_array($details) ? json_encode($details) : $details;
                    $message .= "\nField: {$field}, Value: {$value}, Failed Rule: {$rule}, Rule Details: {$ruleDetails}";
                }
            }

            throw new InvalidArgumentException($message);
        }
    }

    private function describeValue(string $field, mixed $value): string
    {
        $safe = ApiLogSanitizer::payload([$field => $value])[$field];

        return is_scalar($safe) ? (string) $safe : (string) json_encode($safe);
    }
}
