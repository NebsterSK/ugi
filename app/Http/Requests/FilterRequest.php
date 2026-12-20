<?php

namespace App\Http\Requests;

use App\Enums\Location;
use App\Enums\PropertyType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FilterRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('filters', 'name')->ignore($this->route('filter')),
            ],
            'property_type' => [
                'required',
                Rule::enum(PropertyType::class),
            ],
            'locations' => [
                'required',
                'array',
                'min:1',
            ],
            'locations.*' => [
                'distinct',
                Rule::enum(Location::class),
            ],
            'price_from' => [
                'nullable',
                'integer',
                'min:0',
            ],
            'price_to' => [
                'nullable',
                'integer',
                'min:0',
                Rule::when($this->filled('price_from'), 'gte:price_from'),
            ],
            'area_from' => [
                'nullable',
                'integer',
                'min:0',
            ],
            'area_to' => [
                'nullable',
                'integer',
                'min:0',
                Rule::when($this->filled('area_from'), 'gte:area_from'),
            ],
            'is_active' => [
                'boolean',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'name.unique' => 'A filter with this name already exists.',
            'locations.required' => 'Select at least one location.',
            'price_to.gte' => 'Price to must be greater than or equal to price from.',
            'area_to.gte' => 'Area to must be greater than or equal to area from.',
        ];
    }

    /**
     * @return array{name: string, property_type: PropertyType, locations: array<array-key, Location>, price_from: int|null, price_to: int|null, area_from: int|null, area_to: int|null, is_active: bool}
     */
    public function filterAttributes(): array
    {
        return [
            'name' => $this->safe()->string('name')->toString(),
            'property_type' => PropertyType::from($this->safe()->string('property_type')->toString()),
            'locations' => $this->safe()->enums('locations', Location::class),
            'price_from' => $this->validatedNullableInteger('price_from'),
            'price_to' => $this->validatedNullableInteger('price_to'),
            'area_from' => $this->validatedNullableInteger('area_from'),
            'area_to' => $this->validatedNullableInteger('area_to'),
            'is_active' => $this->boolean('is_active'),
        ];
    }

    protected function validatedNullableInteger(string $key): ?int
    {
        return $this->safe()->filled($key) ? $this->safe()->integer($key) : null;
    }
}
