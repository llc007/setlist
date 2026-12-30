<?php

use App\Models\Banda;
use App\Models\Cancion;
use App\Models\Categoria;
use App\Models\User;
use App\Services\ChordTransposer;
use App\Services\SongAiParserService;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    config()->set('services.gemini.api_key', 'test-gemini-key');
    config()->set('services.gemini.model', 'gemini-3.5-flash-lite');
    config()->set('services.gemini.fallback_models', ['gemini-3.8-flash']);
    config()->set('services.gemini.base_url', 'https://generativelanguage.googleapis.com/v1beta');
});

function fakeGeminiSuccessResponse(array $payload): array
{
    return [
        'candidates' => [
            [
                'content' => [
                    'parts' => [
                        [
                            'text' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                        ],
                    ],
                ],
            ],
        ],
    ];
}

it('requires authentication to access the AI song importer page', function () {
    $this->get(route('repertorio.importar-ia'))
        ->assertRedirect(route('login'));
});

it('renders the AI song importer page and pre-selects band from query string', function () {
    $user = User::factory()->create();
    $banda = Banda::create([
        'nombre' => 'Banda Juvenil',
        'slug' => 'banda-juvenil',
        'tipo_ambito' => 'secular',
    ]);
    $banda->miembros()->attach($user->id, ['rol' => 'Administrador de Banda']);

    actingAs($user)
        ->get(route('repertorio.importar-ia', ['banda' => $banda->slug]))
        ->assertOk()
        ->assertSeeLivewire('pages::repertorio.importar-ia')
        ->assertSee('Importar Canción con IA');

    Livewire::actingAs($user)
        ->withQueryParams(['banda' => $banda->slug])
        ->test('pages::repertorio.importar-ia')
        ->assertSet('banda_id', (string) $banda->id)
        ->assertSet('ambito', 'secular');
});

it('shows configuration warning when Gemini API key is missing', function () {
    config()->set('services.gemini.api_key', null);
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('pages::repertorio.importar-ia')
        ->assertSee('API Key de Google Gemini no configurada')
        ->call('cambiarModoEntrada', 'texto')
        ->set('textoEntrada', "G        D\nDios es bueno todo el tiempo")
        ->call('procesarConIA')
        ->assertSet('procesado', false)
        ->assertSee('Agrega GEMINI_API_KEY en tu archivo .env');
});

it('parses text with Gemini and saves the formatted song into the band repertoire', function () {
    $user = User::factory()->create();
    $banda = Banda::create([
        'nombre' => 'Coro Central',
        'slug' => 'coro-central',
        'tipo_ambito' => 'cristiano',
    ]);
    $banda->miembros()->attach($user->id, ['rol' => 'Administrador de Banda']);

    $categoria = Categoria::create([
        'nombre' => 'Adoración',
        'slug' => 'adoracion',
        'ambito' => 'cristiano',
    ]);

    $letraFormateada = "[Intro] G  D  Em  C\n\n[Estrofa 1]\nG              D\nCuán grande es Él\nEm            C\nCántalo hoy";

    Http::fake([
        'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent' => Http::response(
            fakeGeminiSuccessResponse([
                'titulo' => 'Cuán Grande es Él',
                'artista' => 'En Espíritu y En Verdad',
                'tono_original' => 'G',
                'ambito' => 'cristiano',
                'categoria_sugerida' => 'Adoracion',
                'letra' => $letraFormateada,
            ]),
            200,
        ),
    ]);

    Livewire::actingAs($user)
        ->withQueryParams(['banda' => $banda->slug])
        ->test('pages::repertorio.importar-ia')
        ->call('cambiarModoEntrada', 'texto')
        ->set('textoEntrada', "Sol Re Mim Do\nCuán grande es Él, cántalo hoy")
        ->call('procesarConIA')
        ->assertHasNoErrors()
        ->assertSet('procesado', true)
        ->assertSet('titulo', 'Cuán Grande es Él')
        ->assertSet('artista', 'En Espíritu y En Verdad')
        ->assertSet('tono_original', 'G')
        ->assertSet('categoria_id', (string) $categoria->id)
        ->assertSet('letra', $letraFormateada)
        ->assertSee('Cuán grande es Él')
        ->call('guardarCancion', true)
        ->assertHasNoErrors();

    Http::assertSent(function (Request $request): bool {
        return $request->hasHeader('x-goog-api-key', 'test-gemini-key')
            && str_contains($request->url(), 'gemini-3.5-flash-lite:generateContent')
            && data_get($request->data(), 'generationConfig.responseMimeType') === 'application/json';
    });

    $cancion = Cancion::where('titulo', 'Cuán Grande es Él')->first();
    expect($cancion)->not->toBeNull()
        ->and($cancion->artista)->toBe('En Espíritu y En Verdad')
        ->and($cancion->tono_original)->toBe('G')
        ->and($cancion->categoria_id)->toBe($categoria->id)
        ->and($cancion->banda_id)->toBe($banda->id)
        ->and($cancion->letra)->toBe($letraFormateada);

    expect($banda->fresh()->repertorio->pluck('id'))->toContain($cancion->id);
});

it('parses an uploaded song photo using Gemini Vision', function () {
    $user = User::factory()->create();

    $letraFormateada = "[Coro]\nC         G\nSanto es el Señor\nAm        F\nDigno de honor";

    Http::fake([
        'https://generativelanguage.googleapis.com/*' => Http::response(
            fakeGeminiSuccessResponse([
                'titulo' => 'Santo es el Señor',
                'artista' => 'Marcos Witt',
                'tono_original' => 'C',
                'ambito' => 'cristiano',
                'categoria_sugerida' => '',
                'letra' => $letraFormateada,
            ]),
            200,
        ),
    ]);

    $foto = UploadedFile::fake()->image('cancion.jpg', 800, 1000);

    Livewire::actingAs($user)
        ->test('pages::repertorio.importar-ia')
        ->set('foto', $foto)
        ->set('notasAdicionales', 'Ignorar notas del borde derecho')
        ->call('procesarConIA')
        ->assertHasNoErrors()
        ->assertSet('procesado', true)
        ->assertSet('titulo', 'Santo es el Señor')
        ->assertSet('tono_original', 'C')
        ->assertSet('letra', $letraFormateada);

    Http::assertSent(function (Request $request): bool {
        $parts = data_get($request->data(), 'contents.0.parts', []);

        return isset($parts[0]['inline_data']['data'])
            && $parts[0]['inline_data']['mime_type'] === 'image/jpeg'
            && str_contains((string) ($parts[1]['text'] ?? ''), 'Ignorar notas del borde derecho');
    });
});

it('can transpose the detected result and save while keeping the form ready for another song', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('pages::repertorio.importar-ia')
        ->set('procesado', true)
        ->set('titulo', 'Canción Transpuesta')
        ->set('tono_original', 'C')
        ->set('letra', "[Coro]\nC     G\nAlabaré")
        ->call('transponerResultado', 2)
        ->assertSet('tono_original', 'D')
        ->assertSet('letra', "[Coro]\nD     A\nAlabaré")
        ->call('guardarCancion', false)
        ->assertHasNoErrors()
        ->assertSet('procesado', false)
        ->assertSet('titulo', '')
        ->assertSet('letra', '');

    $this->assertDatabaseHas('canciones', [
        'titulo' => 'Canción Transpuesta',
        'tono_original' => 'D',
        'letra' => "[Coro]\nD     A\nAlabaré",
    ]);
});

it('prevents saving a song into a band the user does not belong to', function () {
    $user = User::factory()->create();
    $otraBanda = Banda::create([
        'nombre' => 'Banda Ajena',
        'slug' => 'banda-ajena',
    ]);

    Livewire::actingAs($user)
        ->test('pages::repertorio.importar-ia')
        ->set('procesado', true)
        ->set('titulo', 'Canción No Autorizada')
        ->set('letra', "[Coro]\nG\nLetra")
        ->set('banda_id', (string) $otraBanda->id)
        ->call('guardarCancion', false)
        ->assertHasErrors(['banda_id']);

    $this->assertDatabaseMissing('canciones', [
        'titulo' => 'Canción No Autorizada',
    ]);
});

it('handles Gemini API errors gracefully', function () {
    $user = User::factory()->create();

    Http::fake([
        'https://generativelanguage.googleapis.com/*' => Http::response([
            'error' => ['message' => 'Quota exceeded'],
        ], 429),
    ]);

    Livewire::actingAs($user)
        ->test('pages::repertorio.importar-ia')
        ->call('cambiarModoEntrada', 'texto')
        ->set('textoEntrada', "G   D\nTexto largo de prueba para analizar")
        ->call('procesarConIA')
        ->assertSet('procesado', false)
        ->assertSee('Se alcanzó el límite temporal de solicitudes de Gemini');
});

it('validates empty text and invalid photo uploads', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('pages::repertorio.importar-ia')
        ->call('procesarConIA')
        ->assertHasErrors(['foto' => 'required'])
        ->call('cambiarModoEntrada', 'texto')
        ->set('textoEntrada', 'corto')
        ->call('procesarConIA')
        ->assertHasErrors(['textoEntrada' => 'min']);
});

it('shows the AI import button in the band repertoire page', function () {
    $user = User::factory()->create();
    $banda = Banda::create([
        'nombre' => 'Banda Con IA',
        'slug' => 'banda-con-ia',
    ]);
    $banda->miembros()->attach($user->id, ['rol' => 'Administrador de Banda']);

    Livewire::actingAs($user)
        ->test('pages::bandas.repertorio.index', ['banda' => $banda])
        ->assertSee('Importar con IA')
        ->assertSeeHtml(route('repertorio.importar-ia', ['banda' => $banda->slug]));
});

it('throws clear exception in SongAiParserService when response JSON is invalid', function () {
    Http::fake([
        'https://generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [
                [
                    'content' => [
                        'parts' => [
                            ['text' => 'esto no es json válido'],
                        ],
                    ],
                ],
            ],
        ], 200),
    ]);

    $service = new SongAiParserService;

    expect(fn () => $service->parseFromText("G D\nAlabaré a mi Señor"))
        ->toThrow(RuntimeException::class, 'formato JSON válido');
});

it('falls back to secondary Gemini model when primary model returns 503 high demand', function () {
    Http::fake([
        'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent' => Http::response([
            'error' => ['message' => 'This model is currently experiencing high demand.'],
        ], 503),
        'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.8-flash:generateContent' => Http::response(
            fakeGeminiSuccessResponse([
                'titulo' => 'Conmigo Va',
                'artista' => 'Generación 12',
                'tono_original' => 'G',
                'ambito' => 'cristiano',
                'categoria_sugerida' => '',
                'letra' => "[Coro]\nG        D\nConmigo va",
            ]),
            200,
        ),
    ]);

    $service = new SongAiParserService;
    $result = $service->parseFromText("G D\nConmigo va");

    expect($result['titulo'])->toBe('Conmigo Va')
        ->and($result['tono_original'])->toBe('G');
});

it('shows a clear Spanish message when all Gemini models are overloaded with 503', function () {
    Http::fake([
        'https://generativelanguage.googleapis.com/*' => Http::response([
            'error' => ['message' => 'This model is currently experiencing high demand.'],
        ], 503),
    ]);

    $service = new SongAiParserService;

    expect(fn () => $service->parseFromText("G D\nConmigo va"))
        ->toThrow(RuntimeException::class, 'alta demanda');
});

it('normalizes Latin chords returned by Gemini to American notation automatically', function () {
    Http::fake([
        'https://generativelanguage.googleapis.com/*' => Http::response(
            fakeGeminiSuccessResponse([
                'titulo' => 'Mora en mi vida',
                'artista' => 'CORO iump Olivar',
                'tono_original' => 'SOL',
                'ambito' => 'cristiano',
                'categoria_sugerida' => '',
                'letra' => "[Estrofa 1]\nG              RE      DO             SOL\nHoy te siento señor Muy dentro de mi vida\n              SOL     FA - SOL\nTu me cuidas señor\n\n[Coro]\n          DO-DOm SOL\nmora en mi vida",
            ]),
            200,
        ),
    ]);

    $service = new SongAiParserService;
    $result = $service->parseFromText("SOL RE DO\nHoy te siento señor");

    expect($result['tono_original'])->toBe('G')
        ->and($result['letra'])->toContain('G              D       C              G')
        ->and($result['letra'])->toContain('              G       F  - G')
        ->and($result['letra'])->toContain('          C-Cm   G')
        ->and($result['letra'])->toContain('mora en mi vida');

    $html = ChordTransposer::renderHtml($result['letra']);
    expect($html)->toContain('text-[#1ed760]');
});
