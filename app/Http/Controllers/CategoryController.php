<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreCategoryRequest;
use App\Http\Requests\UpdateCategoryRequest;
use App\Models\Agent;
use App\Models\Category;
use App\Models\CategoryClinicalField;
use App\Models\Extra;
use App\Models\ExtraCategory;
use App\Models\Fee;
use App\Models\Material;
use App\Models\MaterialCategory;
use App\Models\Service;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CategoryController extends Controller
{
    /**
     * Display a listing of categories
     */
    public function index(Request $request)
    {
        $organizationId = current_organization_id();

        $archivedServicesCount = Service::forOrganization($organizationId)->onlyTrashed()->count();

        // Only return JSON if explicitly requested via AJAX (lista + counts para badges)
        if ($request->ajax() && $request->header('X-Requested-With') === 'XMLHttpRequest') {
            $categories = $this->sidebarCategoriesQuery($organizationId)->get();

            return response()->json([
                'categories' => $categories,
                'archived_services_count' => $archivedServicesCount,
            ]);
        }

        $selectedCategory = null; // por defeito: "Todas as categorias"
        $categories = $this->sidebarCategoriesQuery($organizationId)
            ->with(['services' => fn ($q) => $q
                ->with([
                    'agents' => fn ($aq) => $aq
                        ->where('agents.status', Agent::STATUS_ACTIVE)
                        ->with(['store:id,name'])
                        ->orderBy('agents.name'),
                    'extras',
                    'fees',
                    'options' => fn ($oq) => $oq->withFutureMarcacoesCount(),
                ])
                ->withCount([
                    'extras',
                    'fees',
                    'agents' => fn ($aq) => $aq->where('agents.status', Agent::STATUS_ACTIVE),
                    'futureActiveMarcacoes as future_marcacoes_count',
                ])
                ->orderBy('sort_order')])
            ->get();
        $extras = Extra::query()
            ->whereHas('extraCategory', fn ($q) => $q->where('organization_id', $organizationId))
            ->with('extraCategory')
            ->orderBy('extra_category_id')
            ->orderBy('sort_order')
            ->get();
        $extraCategories = ExtraCategory::forOrganization($organizationId)->orderBy('sort_order')
            ->with(['extras' => fn ($q) => $q->orderBy('sort_order')])
            ->get();
        $fees = Fee::forOrganization($organizationId)->orderBy('sort_order')->orderBy('name')->get();
        $materials = Material::forOrganization($organizationId)
            ->with('materialCategory:id,name,color')
            ->ordered()
            ->get();
        $materialCategories = MaterialCategory::forOrganization($organizationId)
            ->orderBy('sort_order')
            ->get();

        return view('services.index', [
            'categories' => $categories,
            'selectedCategory' => $selectedCategory,
            'extras' => $extras,
            'extraCategories' => $extraCategories,
            'fees' => $fees,
            'materials' => $materials,
            'materialCategories' => $materialCategories,
            'archivedServicesCount' => $archivedServicesCount,
        ]);
    }

    /**
     * Display the specified category (for AJAX)
     */
    public function show(Request $request, Category $category)
    {
        if ($request->ajax() || $request->wantsJson()) {
            $category->load(['clinicalFields' => fn ($q) => $q->ordered()]);

            return response()->json(array_merge($category->toArray(), [
                'clinical_fields' => $category->clinicalFields->map(fn (CategoryClinicalField $f) => $f->toSchemaArray())->values()->all(),
            ]));
        }

        return redirect()->route('services.index');
    }

    /**
     * Store a newly created category
     */
    public function store(StoreCategoryRequest $request)
    {
        $data = $request->validated();
        $data['hidden_from_booking'] = $request->boolean('hidden_from_booking');
        $data['hidden_from_agenda'] = $request->boolean('hidden_from_agenda');
        $organizationId = current_organization_id();

        // Set sort_order if not provided
        if (! isset($data['sort_order'])) {
            $maxOrder = Category::forOrganization($organizationId)->max('sort_order') ?? 0;
            $data['sort_order'] = $maxOrder + 1;
        }

        $data['organization_id'] = $organizationId;
        $category = Category::create($data);

        // Check if it's an AJAX request by checking headers
        if ($request->ajax() || $request->header('X-Requested-With') === 'XMLHttpRequest' || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Categoria criada com sucesso.',
                'category' => $category,
            ]);
        }

        return redirect()->route('services.index')
            ->with('success', 'Categoria criada com sucesso.');
    }

    /**
     * Update the specified category
     */
    public function update(UpdateCategoryRequest $request, Category $category)
    {
        $data = $request->validated();
        $data['hidden_from_booking'] = $request->boolean('hidden_from_booking');
        $data['hidden_from_agenda'] = $request->boolean('hidden_from_agenda');
        $category->update($data);

        if ($request->ajax() || $request->header('X-Requested-With') === 'XMLHttpRequest' || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Categoria atualizada com sucesso.',
                'category' => $category->fresh(),
            ]);
        }

        return redirect()->route('services.index')
            ->with('success', 'Categoria atualizada com sucesso.');
    }

    /**
     * Arquiva a categoria (soft-delete) e todos os seus serviços activos.
     */
    public function destroy(Request $request, Category $category)
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $user->canDeleteCatalogServicesAndCategories()) {
            if ($request->ajax() || $request->header('X-Requested-With') === 'XMLHttpRequest' || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Sem permissão para arquivar categorias.',
                ], 403);
            }

            return redirect()->route('services.index')
                ->with('error', 'Sem permissão para arquivar categorias.');
        }

        $archivedServices = 0;
        DB::transaction(function () use ($category, &$archivedServices): void {
            $services = Service::query()->where('category_id', $category->id)->get();
            foreach ($services as $service) {
                $service->delete();
                $archivedServices++;
            }
            if (! $category->trashed()) {
                $category->delete();
            }
        });

        $message = $archivedServices > 0
            ? "Categoria e {$archivedServices} serviço(s) movidos para o Arquivo."
            : 'Categoria movida para o Arquivo.';

        if ($request->ajax() || $request->header('X-Requested-With') === 'XMLHttpRequest' || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'archived_services_count' => Service::forOrganization(current_organization_id())->onlyTrashed()->count(),
            ]);
        }

        return redirect()->route('services.index')->with('success', $message);
    }

    /**
     * Restaura uma categoria do Arquivo e todos os seus serviços arquivados.
     */
    public function restore(int $id): JsonResponse
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $user->canDeleteCatalogServicesAndCategories()) {
            return response()->json([
                'success' => false,
                'message' => 'Sem permissão para restaurar categorias.',
            ], 403);
        }

        $category = Category::withTrashed()
            ->forOrganization(current_organization_id())
            ->whereKey($id)
            ->first();

        if (! $category) {
            return response()->json([
                'success' => false,
                'message' => 'Categoria não encontrada no Arquivo.',
            ], 404);
        }

        $restoredServices = 0;
        DB::transaction(function () use ($category, &$restoredServices): void {
            if ($category->trashed()) {
                $category->restore();
            }
            $services = Service::onlyTrashed()->where('category_id', $category->id)->get();
            foreach ($services as $service) {
                $service->restore();
                $restoredServices++;
            }
        });

        return response()->json([
            'success' => true,
            'message' => $restoredServices > 0
                ? "Categoria e {$restoredServices} serviço(s) restaurados."
                : 'Categoria restaurada.',
            'category' => $category->fresh(),
            'archived_services_count' => Service::forOrganization(current_organization_id())->onlyTrashed()->count(),
        ]);
    }

    /**
     * Categorias visíveis na sidebar: activas, e sem “só serviços no Arquivo”.
     * (Categorias novas vazias continuam visíveis.)
     *
     * @return \Illuminate\Database\Eloquent\Builder<Category>
     */
    private function sidebarCategoriesQuery(int $organizationId)
    {
        // Activas; esconde as que só têm serviços no Arquivo (vazias novas continuam).
        return Category::forOrganization($organizationId)
            ->orderBy('sort_order')
            ->withCount('services')
            ->where(function ($q) {
                $q->has('services')
                    ->orWhereDoesntHave('services', fn ($sq) => $sq->onlyTrashed());
            });
    }

    /**
     * Reorder categories
     */
    public function reorder(Request $request): JsonResponse
    {
        $request->validate([
            'order' => ['required', 'array'],
            'order.*' => ['required', 'integer', 'exists:categories,id'],
        ]);

        $organizationId = current_organization_id();
        $idsInOrg = Category::forOrganization($organizationId)
            ->whereIn('id', $request->order)
            ->pluck('id')
            ->count();
        if ($idsInOrg !== count($request->order)) {
            return response()->json([
                'success' => false,
                'message' => 'Ordem inválida para esta organização.',
            ], 422);
        }

        foreach ($request->order as $index => $categoryId) {
            Category::forOrganization($organizationId)->whereKey($categoryId)->update(['sort_order' => $index + 1]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Ordem das categorias atualizada com sucesso.',
        ]);
    }

    /**
     * List clinical fields for a category.
     */
    public function clinicalFieldsIndex(Category $category): JsonResponse
    {
        $fields = $category->clinicalFields()->ordered()->get()
            ->map(fn (CategoryClinicalField $f) => $f->toSchemaArray())
            ->values();

        return response()->json(['clinical_fields' => $fields]);
    }

    /**
     * Create a clinical field on a category.
     */
    public function clinicalFieldsStore(Request $request, Category $category): JsonResponse
    {
        $data = $this->validateClinicalField($request, $category);
        $maxOrder = (int) $category->clinicalFields()->max('sort_order');
        $field = $category->clinicalFields()->create([
            'organization_id' => (int) ($category->organization_id ?: current_organization_id()),
            'key' => $data['key'],
            'label' => $data['label'],
            'input_type' => $data['input_type'],
            'options' => $data['options'] ?? null,
            'sort_order' => $data['sort_order'] ?? ($maxOrder + 1),
            'is_active' => $data['is_active'] ?? true,
            'is_required' => $data['is_required'] ?? false,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Campo criado.',
            'field' => $field->toSchemaArray(),
        ], 201);
    }

    /**
     * Update a clinical field.
     */
    public function clinicalFieldsUpdate(Request $request, Category $category, CategoryClinicalField $clinicalField): JsonResponse
    {
        $this->assertFieldBelongsToCategory($category, $clinicalField);
        $data = $this->validateClinicalField($request, $category, $clinicalField);
        // A chave é imutável após criar — preserva histórico nas fichas das marcações.
        $clinicalField->update([
            'label' => $data['label'],
            'input_type' => $data['input_type'],
            'options' => $data['options'] ?? null,
            'sort_order' => $data['sort_order'] ?? $clinicalField->sort_order,
            'is_active' => $data['is_active'] ?? $clinicalField->is_active,
            'is_required' => $data['is_required'] ?? $clinicalField->is_required,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Campo atualizado.',
            'field' => $clinicalField->fresh()->toSchemaArray(),
        ]);
    }

    /**
     * Soft-deactivate / delete clinical field (deactivate by default to preserve history keys).
     */
    public function clinicalFieldsDestroy(Category $category, CategoryClinicalField $clinicalField): JsonResponse
    {
        $this->assertFieldBelongsToCategory($category, $clinicalField);
        $clinicalField->update(['is_active' => false]);

        return response()->json([
            'success' => true,
            'message' => 'Campo desactivado.',
        ]);
    }

    /**
     * Reorder clinical fields.
     */
    public function clinicalFieldsReorder(Request $request, Category $category): JsonResponse
    {
        $request->validate([
            'order' => ['required', 'array'],
            'order.*' => ['required', 'integer'],
        ]);
        $ids = $category->clinicalFields()->whereIn('id', $request->order)->pluck('id')->all();
        if (count($ids) !== count($request->order)) {
            return response()->json(['success' => false, 'message' => 'Ordem inválida.'], 422);
        }
        foreach ($request->order as $index => $fieldId) {
            CategoryClinicalField::query()
                ->where('category_id', $category->id)
                ->whereKey($fieldId)
                ->update(['sort_order' => $index + 1]);
        }

        return response()->json(['success' => true, 'message' => 'Ordem atualizada.']);
    }

    private function assertFieldBelongsToCategory(Category $category, CategoryClinicalField $field): void
    {
        abort_unless((int) $field->category_id === (int) $category->id, 404);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateClinicalField(Request $request, Category $category, ?CategoryClinicalField $existing = null): array
    {
        $keyRule = Rule::unique('category_clinical_fields', 'key')
            ->where(fn ($q) => $q->where('category_id', $category->id));
        if ($existing) {
            $keyRule = $keyRule->ignore($existing->id);
        }

        $data = $request->validate([
            'key' => ['nullable', 'string', 'max:64', 'regex:/^[a-z][a-z0-9_]*$/', $keyRule],
            'label' => ['required', 'string', 'max:255'],
            'input_type' => ['required', Rule::in(CategoryClinicalField::inputTypes())],
            'options' => ['nullable', 'array'],
            'options.*' => ['nullable'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'is_required' => ['sometimes', 'boolean'],
        ]);

        $label = trim((string) $data['label']);
        $key = trim((string) ($data['key'] ?? ''));
        if ($key === '') {
            $key = Str::slug($label, '_');
            $key = preg_replace('/[^a-z0-9_]/', '', strtolower((string) $key)) ?: 'campo';
            if (! preg_match('/^[a-z]/', $key)) {
                $key = 'c_'.$key;
            }
            $base = $key;
            $i = 2;
            while (CategoryClinicalField::query()
                ->where('category_id', $category->id)
                ->when($existing, fn ($q) => $q->where('id', '!=', $existing->id))
                ->where('key', $key)
                ->exists()) {
                $key = $base.'_'.$i;
                $i++;
            }
            $data['key'] = $key;
        }

        if ($data['input_type'] === CategoryClinicalField::TYPE_MATERIAL) {
            $rawIds = collect($data['options'] ?? [])
                ->map(fn ($id) => (int) $id)
                ->filter(fn ($id) => $id > 0)
                ->unique()
                ->values();
            if ($rawIds->isNotEmpty()) {
                $validIds = Material::forOrganization(current_organization_id())
                    ->whereIn('id', $rawIds->all())
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
                $invalid = $rawIds->reject(fn ($id) => in_array($id, $validIds, true))->values();
                if ($invalid->isNotEmpty()) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'options' => ['Um ou mais materiais selecionados são inválidos.'],
                    ]);
                }
                $data['options'] = array_map('strval', $validIds);
            } else {
                $data['options'] = [];
            }
        } else {
            $needsOptions = in_array($data['input_type'], [
                CategoryClinicalField::TYPE_SELECT,
                CategoryClinicalField::TYPE_MULTISELECT,
            ], true);
            $options = array_values(array_filter(array_map(
                fn ($o) => trim((string) $o),
                $data['options'] ?? []
            ), fn ($o) => $o !== ''));
            if ($needsOptions && $options === []) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'options' => ['Indique pelo menos uma opção para este tipo de campo.'],
                ]);
            }
            $data['options'] = $needsOptions ? $options : null;
        }
        $data['label'] = $label;
        $data['is_active'] = $request->has('is_active') ? $request->boolean('is_active') : ($existing?->is_active ?? true);
        $data['is_required'] = $request->has('is_required') ? $request->boolean('is_required') : ($existing?->is_required ?? false);

        return $data;
    }
}
