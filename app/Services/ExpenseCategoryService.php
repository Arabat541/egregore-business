<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\Expense\CategoryInUseException;
use App\Exceptions\Expense\DuplicateCategoryNameException;
use App\Models\ExpenseCategory;

final class ExpenseCategoryService
{
    public function create(array $validated, int $shopId): ExpenseCategory
    {
        $exists = ExpenseCategory::where('shop_id', $shopId)
            ->where('name', $validated['name'])
            ->exists();

        if ($exists) {
            throw new DuplicateCategoryNameException();
        }

        return ExpenseCategory::create([
            'shop_id'           => $shopId,
            'name'              => $validated['name'],
            'icon'              => $validated['icon'] ?? 'bi-tag', // police Bootstrap Icons chargée par le layout
            'color'             => $validated['color'],
            'description'       => $validated['description'] ?? null,
            'monthly_budget'    => $validated['monthly_budget'] ?? null,
            'requires_approval' => $validated['requires_approval'] ?? false,
        ]);
    }

    public function update(ExpenseCategory $category, array $validated, int $shopId): void
    {
        $exists = ExpenseCategory::where('shop_id', $shopId)
            ->where('name', $validated['name'])
            ->where('id', '!=', $category->id)
            ->exists();

        if ($exists) {
            throw new DuplicateCategoryNameException();
        }

        $category->update($validated);
    }

    public function delete(ExpenseCategory $category): void
    {
        if ($category->expenses()->count() > 0) {
            throw new CategoryInUseException();
        }

        $category->delete();
    }
}
