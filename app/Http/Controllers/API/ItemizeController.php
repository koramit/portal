<?php

namespace App\Http\Controllers\API;

use App\APIs\HealthcareServiceAPI;
use App\APIs\ItemizeAPI;
use App\Http\Controllers\Controller;
use App\Traits\ServiceAccessLoggable;
use Illuminate\Http\Request;

class ItemizeController extends Controller
{
    use ServiceAccessLoggable;

    public function __invoke(Request $request)
    {
        $validated = $request->validate([
            'category' => ['required', 'in:drug,supply,department,doctor,title,clinic,pharmacy'],
            'id' => ['exclude_unless:category,clinic,pharmacy', 'nullable', 'string'],
            'search' => ['nullable', 'string'],
            'item_status' => ['nullable', 'in:ALL,Enable,Disable'],
        ]);

        $category = $validated['category'];
        $data = match ($category) {
            'clinic' => (new HealthcareServiceAPI)->getServices('C', $validated['id'] ?? null),
            'pharmacy' => (new HealthcareServiceAPI)->getServices('PH', $validated['id'] ?? null),
            default => (new ItemizeAPI)->getItem($category, $validated['search'] ?? '', $validated['item_status'] ?? 'ALL'),
        };
        $this->log(
            $request->bearerToken(),
            $validated,
            $request->route()->getName(),
            $data['found'] ?? false,
        );

        return $data;
    }
}
