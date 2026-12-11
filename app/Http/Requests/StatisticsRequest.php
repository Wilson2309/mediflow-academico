<?php

namespace App\Http\Requests;

use App\Support\Statistics\StatisticsIndicatorCatalog;
use Carbon\Carbon;
use Closure;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

class StatisticsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return auth()->check();
    }

    protected function prepareForValidation(): void
    {
        $value = $this->input('indicator');
        $indicator = is_string($value) ? $value : '';
        $metadata = StatisticsIndicatorCatalog::find($indicator);

        $this->merge([
            'period' => $this->input('period', 'this_month'),
            'chart_type' => $this->input('chart_type', $metadata['default_chart_type'] ?? null),
        ]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $value = $this->input('indicator');
        $indicator = StatisticsIndicatorCatalog::find(is_string($value) ? $value : '');

        return [
            'indicator' => ['bail', 'required', 'string', Rule::in(StatisticsIndicatorCatalog::keys())],
            'period' => ['bail', 'required', 'string', Rule::in(StatisticsIndicatorCatalog::periodKeys())],
            'chart_type' => ['bail', 'required', 'string', Rule::in($indicator['allowed_chart_types'] ?? [])],
            'start_date' => [
                'bail',
                Rule::requiredIf(fn () => $this->input('period') === 'custom'),
                'nullable',
                'string',
                'date_format:Y-m-d',
            ],
            'end_date' => [
                'bail',
                Rule::requiredIf(fn () => $this->input('period') === 'custom'),
                'nullable',
                'string',
                'date_format:Y-m-d',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if ($this->input('period') !== 'custom' || ! $this->input('start_date') || ! $value) {
                        return;
                    }

                    $startValue = $this->input('start_date');
                    if (! is_string($startValue) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $startValue)
                        || ! Carbon::hasFormat($startValue, 'Y-m-d')) {
                        return;
                    }

                    $timezone = config('app.timezone', 'America/Guayaquil');
                    $start = Carbon::parse((string) $this->input('start_date'), $timezone)->startOfDay();
                    $end = Carbon::parse((string) $value, $timezone)->endOfDay();

                    if ($end->lt($start)) {
                        $fail('La fecha Hasta debe ser igual o posterior a la fecha Desde.');
                    }

                    if ((int) $start->diffInDays($end) + 1 > 366) {
                        $fail('El rango personalizado no puede superar 366 días.');
                    }
                },
            ],
            'branch_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'branch_ids' => ['prohibited'],
            'scope' => ['bail', 'nullable', 'string', Rule::in(['branch', 'all_authorized', 'historical', 'legacy'])],
            'clinic_id' => ['prohibited'],
            'user_id' => ['prohibited'],
            'role' => ['prohibited'],
            'permission' => ['prohibited'],
            'permissions' => ['prohibited'],
            'series' => ['prohibited'],
            'chart_data' => ['prohibited'],
            'svg' => ['prohibited'],
            'base64' => ['prohibited'],
            'column' => ['prohibited'],
            'order_by' => ['prohibited'],
            'model' => ['prohibited'],
            'table' => ['prohibited'],
            'raw' => ['prohibited'],
            'sql' => ['prohibited'],
        ];
    }

    protected function failedValidation(Validator $validator): never
    {
        throw new HttpResponseException(response()->json([
            'message' => 'Los datos enviados no son válidos.',
            'errors' => $validator->errors()->toArray(),
        ], 422));
    }
}
