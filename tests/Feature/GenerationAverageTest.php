<?php

namespace Tests\Feature;

use App\Filament\Widgets\GenerationChart;
use App\Models\ConsumerUnit;
use App\Models\SolarGeneration;
use App\Models\User;
use App\Services\Dashboard\EnergyDashboard;
use App\Services\Documents\DocumentImporter;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use ReflectionMethod;
use Tests\TestCase;

class GenerationAverageTest extends TestCase
{
    use RefreshDatabase;

    private ConsumerUnit $generator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $importer = app(DocumentImporter::class);
        foreach (['demonstrativo_2026_11.txt', 'fatura_geradora_2026_11.txt', 'fatura_recebedora_a_2026_11.txt'] as $file) {
            $importer->importText(file_get_contents(__DIR__.'/../Fixtures/'.$file));
        }

        $this->generator = ConsumerUnit::where('role', 'generator')->firstOrFail();
    }

    private function generation(string $month, float $kwh): void
    {
        SolarGeneration::create(['consumer_unit_id' => $this->generator->id, 'reference_month' => $month.'-01', 'generated_kwh' => $kwh]);
    }

    /** @return array<string, mixed> */
    private function chartData(array $filters = []): array
    {
        $component = Livewire::test(GenerationChart::class, ['pageFilters' => $filters])->instance();
        $method = new ReflectionMethod($component, 'getData');

        return $method->invoke($component);
    }

    public function test_average_only_counts_months_with_generation_informed(): void
    {
        $this->generation('2026-09', 1000);
        $this->generation('2026-11', 2000);

        // outubro tem dados (faturas/histórico) mas nenhuma geração informada: não entra como zero
        $this->assertSame(1500.0, EnergyDashboard::make(null, '2026-09', '2026-11')->generationAverage());
        $this->assertSame(2000.0, EnergyDashboard::make(null, '2026-10', '2026-11')->generationAverage());
        $this->assertSame(1000.0, EnergyDashboard::make(null, '2026-09', '2026-10')->generationAverage());
    }

    public function test_average_is_null_without_any_generation(): void
    {
        $this->assertNull(EnergyDashboard::make()->generationAverage());
    }

    public function test_average_is_rounded_to_two_decimals(): void
    {
        $this->generation('2026-09', 100);
        $this->generation('2026-10', 100);
        $this->generation('2026-11', 101);

        $this->assertSame(100.33, EnergyDashboard::make(null, '2026-09', '2026-11')->generationAverage());
    }

    public function test_web_chart_draws_the_average_as_a_flat_line_like_the_grid_consumption(): void
    {
        $this->actingAs(User::factory()->administrator()->create());
        $this->generation('2026-09', 1000);
        $this->generation('2026-11', 2000);

        $data = $this->chartData(['from' => '2026-09', 'to' => '2026-11']);
        $lines = collect($data['datasets'])->where('type', 'line')->keyBy('label');

        $this->assertTrue($lines->has('Consumo da rede (UC geradora)'));
        $average = $lines->first(fn ($dataset, $label) => str_starts_with($label, 'Média da geração'));
        $this->assertNotNull($average);
        $this->assertSame('Média da geração (1.500 kWh/mês)', $average['label']);
        $this->assertSame(array_fill(0, count($data['labels']), 1500.0), $average['data']);
        $this->assertSame(0.3, $average['tension']);
    }

    public function test_web_chart_has_no_average_line_without_generation(): void
    {
        $this->actingAs(User::factory()->administrator()->create());

        $labels = collect($this->chartData()['datasets'])->pluck('label');

        $this->assertFalse($labels->contains(fn ($label) => str_starts_with($label, 'Média da geração')));
    }

    public function test_api_dashboard_returns_the_generation_average(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('Administrador');
        Sanctum::actingAs($admin);
        $this->generation('2026-09', 1000);
        $this->generation('2026-11', 2000);

        $this->getJson('/api/v1/dashboard?from=2026-09&to=2026-11')->assertOk()->assertJsonPath('generation.average', 1500);
        $this->getJson('/api/v1/dashboard?from=2026-10&to=2026-10')->assertOk()->assertJsonPath('generation.average', null);
    }
}
