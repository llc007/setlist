<?php

use App\Models\Banda;
use App\Models\Cancion;
use App\Models\Categoria;
use App\Services\ChordTransposer;
use App\Services\SongAiParserService;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

new #[Layout('components.layouts.app.sidebar')] class extends Component {
    use WithFileUploads;

    #[Url(as: 'banda')]
    public string $bandaSlug = '';

    public string $modoEntrada = 'foto';

    /** @var TemporaryUploadedFile|null */
    public $foto = null;

    public string $textoEntrada = '';

    public string $notasAdicionales = '';

    public bool $procesado = false;

    public string $vistaResultado = 'preview';

    public int $columnasPreview = 2;

    public ?string $errorMessage = null;

    // Campos de la canción detectada
    public string $titulo = '';

    public string $artista = '';

    public string $tono_original = '';

    public string $categoria_id = '';

    public string $ambito = 'cristiano';

    public string $letra = '';

    public string $banda_id = '';

    public bool $es_publica = true;

    public function mount(): void
    {
        $bandas = $this->getAllowedBandas();

        $selectedBanda = null;

        if ($this->bandaSlug !== '') {
            $selectedBanda = $bandas->firstWhere('slug', $this->bandaSlug);
        }

        if (! $selectedBanda && session()->has('active_banda_id')) {
            $selectedBanda = $bandas->firstWhere('id', (int) session('active_banda_id'));
        }

        if ($selectedBanda) {
            $this->banda_id = (string) $selectedBanda->id;
            if (in_array($selectedBanda->tipo_ambito, ['cristiano', 'secular'], true)) {
                $this->ambito = $selectedBanda->tipo_ambito;
            }
        }
    }

    public function cambiarModoEntrada(string $modo): void
    {
        if (! in_array($modo, ['foto', 'texto'], true)) {
            return;
        }

        $this->modoEntrada = $modo;
        $this->errorMessage = null;
        $this->resetErrorBag();
    }

    public function quitarFoto(): void
    {
        $this->foto = null;
        $this->resetErrorBag('foto');
    }

    public function procesarConIA(SongAiParserService $parser): void
    {
        $this->errorMessage = null;
        $this->resetErrorBag();

        if (! $parser->isConfigured()) {
            $this->errorMessage = 'La API Key de Google Gemini no está configurada. Agrega GEMINI_API_KEY en tu archivo .env.';

            return;
        }

        $categorias = Categoria::orderBy('nombre')->get();
        $nombresCategorias = $categorias->pluck('nombre')->all();

        try {
            if ($this->modoEntrada === 'foto') {
                $this->validate([
                    'foto' => ['required', 'image', 'max:10240'],
                    'notasAdicionales' => ['nullable', 'string', 'max:500'],
                ], [
                    'foto.required' => 'Debes seleccionar o tomar una foto de la canción.',
                    'foto.image' => 'El archivo debe ser una imagen válida (JPG, PNG o WEBP).',
                    'foto.max' => 'La imagen no debe superar los 10 MB.',
                ]);

                $contents = (string) file_get_contents($this->foto->getRealPath());
                $mimeType = $this->foto->getMimeType() ?: 'image/jpeg';

                $resultado = $parser->parseFromImage(
                    $contents,
                    $mimeType,
                    $this->notasAdicionales,
                    $nombresCategorias,
                );
            } else {
                $this->validate([
                    'textoEntrada' => ['required', 'string', 'min:10'],
                ], [
                    'textoEntrada.required' => 'Debes pegar la letra o el texto con acordes para analizar.',
                    'textoEntrada.min' => 'Ingresa al menos 10 caracteres para que la IA pueda detectar la canción.',
                ]);

                $resultado = $parser->parseFromText($this->textoEntrada, $nombresCategorias);
            }
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->errorMessage = $e->getMessage();

            return;
        }

        $this->titulo = $resultado['titulo'];
        $this->artista = $resultado['artista'];
        $this->tono_original = $resultado['tono_original'];
        $this->ambito = $resultado['ambito'];
        $this->letra = $resultado['letra'];
        $this->categoria_id = $this->matchCategoriaId($categorias, $resultado['categoria_sugerida']);
        $this->procesado = true;
        $this->vistaResultado = 'preview';

        Flux::toast(text: 'Canción analizada y formateada correctamente.', variant: 'success');
    }

    public function transponerResultado(int $semitonos): void
    {
        if ($semitonos === 0) {
            return;
        }

        if ($this->tono_original !== '') {
            $this->tono_original = ChordTransposer::transponerAcorde($this->tono_original, $semitonos);
        }

        if ($this->letra !== '') {
            $this->letra = ChordTransposer::transponerTexto($this->letra, $semitonos);
        }
    }

    public function toggleColumnasPreview(): void
    {
        $this->columnasPreview = $this->columnasPreview === 1 ? 2 : 1;
    }

    public function limpiarFormulario(): void
    {
        $this->reset([
            'foto',
            'textoEntrada',
            'notasAdicionales',
            'procesado',
            'errorMessage',
            'titulo',
            'artista',
            'tono_original',
            'categoria_id',
            'letra',
        ]);
        $this->vistaResultado = 'preview';
        $this->resetErrorBag();
    }

    public function guardarCancion(bool $irACancion = true): mixed
    {
        $validated = $this->validate([
            'titulo' => ['required', 'string', 'max:255'],
            'artista' => ['nullable', 'string', 'max:255'],
            'tono_original' => ['nullable', 'string', 'max:10'],
            'categoria_id' => ['nullable', 'exists:categorias,id'],
            'ambito' => ['required', 'in:cristiano,secular'],
            'letra' => ['required', 'string'],
            'banda_id' => ['nullable', 'integer'],
            'es_publica' => ['boolean'],
        ], [
            'titulo.required' => 'El título de la canción es obligatorio.',
            'letra.required' => 'La letra y acordes no pueden estar vacíos.',
        ]);

        $bandaSeleccionada = null;
        if (! empty($validated['banda_id'])) {
            $bandaSeleccionada = $this->getAllowedBandas()->firstWhere('id', (int) $validated['banda_id']);
            if (! $bandaSeleccionada) {
                $this->addError('banda_id', 'No tienes permiso para guardar canciones en esa banda.');

                return null;
            }
        }

        $cancion = Cancion::create([
            'titulo' => $validated['titulo'],
            'artista' => ! empty($validated['artista']) ? $validated['artista'] : null,
            'tono_original' => ! empty($validated['tono_original']) ? $validated['tono_original'] : null,
            'categoria_id' => ! empty($validated['categoria_id']) ? $validated['categoria_id'] : null,
            'ambito' => $validated['ambito'],
            'letra' => $validated['letra'],
            'banda_id' => $bandaSeleccionada?->id,
            'es_publica' => $validated['es_publica'],
        ]);

        if ($bandaSeleccionada) {
            $bandaSeleccionada->repertorio()->syncWithoutDetaching([$cancion->id]);
        }

        if ($irACancion) {
            session()->flash('status', 'Canción importada con IA y guardada correctamente.');

            return $this->redirect(route('ver-cancion', $cancion->id), navigate: true);
        }

        $this->limpiarFormulario();
        session()->flash('status', 'Canción "'.$cancion->titulo.'" guardada. Ya puedes procesar la siguiente.');
        Flux::toast(text: 'Canción guardada correctamente.', variant: 'success');

        return null;
    }

    /**
     * @param  Collection<int, Categoria>  $categorias
     */
    private function matchCategoriaId(Collection $categorias, string $sugerida): string
    {
        if ($sugerida === '') {
            return '';
        }

        $normalizada = Str::lower(Str::ascii(trim($sugerida)));
        $match = $categorias->first(function (Categoria $cat) use ($normalizada): bool {
            return Str::lower(Str::ascii($cat->nombre)) === $normalizada;
        });

        return $match ? (string) $match->id : '';
    }

    /**
     * @return Collection<int, Banda>
     */
    private function getAllowedBandas(): Collection
    {
        $user = auth()->user();

        if (! $user) {
            return collect();
        }

        if ($user->hasRole('SuperAdministrador')) {
            return Banda::orderBy('nombre')->get();
        }

        return $user->bandas()->orderBy('nombre')->get();
    }

    public function render(SongAiParserService $parser): mixed
    {
        $bandas = $this->getAllowedBandas();
        $categorias = Categoria::orderBy('nombre')->get();

        return view('pages.repertorio.⚡importar-ia', [
            'isConfigured' => $parser->isConfigured(),
            'bandas' => $bandas,
            'categorias' => $categorias,
            'previewHtml' => $this->letra !== ''
                ? ChordTransposer::renderHtml($this->letra, 0, 12, $this->columnasPreview)
                : '',
        ])->title('Importar Canción con IA');
    }
};
?>

<div class="space-y-6">
    <!-- Encabezado -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <div class="flex items-center gap-2.5 flex-wrap">
                <flux:heading size="xl" level="1">{{ __('Importar Canción con IA') }}</flux:heading>
                <flux:badge color="emerald" size="sm" icon="sparkles">Gemini IA</flux:badge>
            </div>
            <flux:text variant="subtle" class="mt-1">
                {{ __('Sube una foto (hoja, cuaderno o captura) o pega texto con acordes para convertirlo automáticamente al formato de la app.') }}
            </flux:text>
        </div>

        <div class="flex items-center gap-2">
            @if ($procesado)
                <flux:button variant="outline" icon="arrow-path" wire:click="limpiarFormulario">
                    {{ __('Nueva Importación') }}
                </flux:button>
            @endif

            @if ($bandaSlug !== '')
                <flux:button variant="ghost" icon="arrow-left" :href="route('bandas.repertorio.index', $bandaSlug)" wire:navigate>
                    {{ __('Volver al Repertorio') }}
                </flux:button>
            @endif
        </div>
    </div>

    <!-- Aviso de configuración faltante -->
    @if (! $isConfigured)
        <flux:callout
            variant="warning"
            icon="exclamation-triangle"
            heading="API Key de Google Gemini no configurada"
            text="Agrega la variable GEMINI_API_KEY en tu archivo .env para habilitar el análisis automático de imágenes y texto con IA."
        />
    @endif

    <!-- Mensaje de estado -->
    @if (session()->has('status'))
        <flux:callout variant="success" icon="check-circle" heading="{{ session('status') }}" />
    @endif

    <!-- Error de procesamiento -->
    @if ($errorMessage)
        <flux:callout variant="danger" icon="x-circle" heading="No se pudo completar el análisis" text="{{ $errorMessage }}" />
    @endif

    <!-- Área Principal -->
    <div class="grid grid-cols-1 xl:grid-cols-12 gap-6 items-start">
        <!-- Columna Izquierda: Entrada (Foto o Texto) -->
        <div class="xl:col-span-5 space-y-4 bg-white dark:bg-zinc-900 p-5 rounded-xl border border-zinc-200 dark:border-zinc-700 shadow-sm">
            <div class="flex items-center justify-between gap-2">
                <flux:heading size="lg">{{ __('1. Fuente de la Canción') }}</flux:heading>

                <!-- Selector Foto / Texto -->
                <div class="inline-flex rounded-lg bg-zinc-100 dark:bg-zinc-800 p-1">
                    <button
                        type="button"
                        wire:click="cambiarModoEntrada('foto')"
                        class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-md text-xs font-semibold transition cursor-pointer {{ $modoEntrada === 'foto' ? 'bg-white dark:bg-zinc-700 text-zinc-900 dark:text-white shadow-xs' : 'text-zinc-600 dark:text-zinc-400 hover:text-zinc-900 dark:hover:text-white' }}"
                    >
                        <flux:icon.photo class="size-4" />
                        <span>{{ __('Foto') }}</span>
                    </button>

                    <button
                        type="button"
                        wire:click="cambiarModoEntrada('texto')"
                        class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-md text-xs font-semibold transition cursor-pointer {{ $modoEntrada === 'texto' ? 'bg-white dark:bg-zinc-700 text-zinc-900 dark:text-white shadow-xs' : 'text-zinc-600 dark:text-zinc-400 hover:text-zinc-900 dark:hover:text-white' }}"
                    >
                        <flux:icon.document-text class="size-4" />
                        <span>{{ __('Texto') }}</span>
                    </button>
                </div>
            </div>

            @if ($modoEntrada === 'foto')
                <div class="space-y-4">
                    <flux:file-upload wire:model="foto" accept="image/*" label="Foto o Captura de la Canción">
                        <flux:file-upload.dropzone
                            heading="Sube o arrastra una imagen aquí"
                            text="JPG, PNG o WEBP hasta 10 MB (cuaderno, hoja impresa o captura)"
                            with-progress
                        />
                    </flux:file-upload>

                    @if ($foto)
                        <div class="rounded-xl border border-zinc-200 dark:border-zinc-700 overflow-hidden bg-zinc-50 dark:bg-zinc-800/50">
                            @if ($foto instanceof \Livewire\Features\SupportFileUploads\TemporaryUploadedFile && $foto->isPreviewable())
                                <div class="max-h-72 overflow-hidden flex items-center justify-center bg-zinc-100 dark:bg-zinc-950">
                                    <img
                                        src="{{ $foto->temporaryUrl() }}"
                                        alt="Vista previa de la foto subida"
                                        class="max-h-72 w-auto object-contain"
                                    />
                                </div>
                            @endif

                            <div class="flex items-center justify-between gap-3 px-3 py-2.5 border-t border-zinc-200 dark:border-zinc-700">
                                <div class="min-w-0">
                                    <p class="text-xs font-semibold text-zinc-800 dark:text-zinc-200 truncate">
                                        {{ $foto->getClientOriginalName() }}
                                    </p>
                                    <p class="text-xs text-zinc-500">
                                        {{ number_format($foto->getSize() / 1024, 1) }} KB
                                    </p>
                                </div>

                                <flux:button variant="ghost" size="xs" icon="trash" wire:click="quitarFoto" class="text-red-500 hover:text-red-600">
                                    {{ __('Quitar') }}
                                </flux:button>
                            </div>
                        </div>
                    @endif

                    <flux:input
                        wire:model="notasAdicionales"
                        label="Indicaciones opcionales para la IA"
                        placeholder="Ej: Convertir acordes de Do/Re/Mi a cifrado americano, ignorar notas al margen..."
                    />
                </div>
            @else
                <div class="space-y-3">
                    <flux:textarea
                        wire:model="textoEntrada"
                        label="Texto de la Canción y Acordes"
                        rows="14"
                        class="font-mono text-xs sm:text-sm"
                        placeholder="Pega aquí la letra con acordes desde WhatsApp, Cifra Club, PDF, Word, cifrado latino (Do, Re, Mi) o formato [G]Letra..."
                    />
                </div>
            @endif

            <div class="pt-2">
                <flux:button
                    variant="primary"
                    icon="sparkles"
                    wire:click="procesarConIA"
                    wire:loading.attr="disabled"
                    wire:target="procesarConIA,foto"
                    class="w-full cursor-pointer"
                >
                    <span wire:loading.remove wire:target="procesarConIA">
                        {{ $procesado ? __('Volver a Analizar con IA') : __('Detectar Letra y Acordes con IA') }}
                    </span>
                    <span wire:loading wire:target="procesarConIA">
                        {{ __('Analizando con Gemini IA...') }}
                    </span>
                </flux:button>
            </div>

            <div class="rounded-lg bg-zinc-50 dark:bg-zinc-800/60 border border-zinc-200/80 dark:border-zinc-700/80 p-3 text-xs text-zinc-600 dark:text-zinc-400 space-y-1">
                <p class="font-semibold text-zinc-800 dark:text-zinc-200">{{ __('Qué convierte automáticamente:') }}</p>
                <p>• {{ __('Detecta título, artista, tono original y estructura ([Intro], [Estrofa], [Coro], [Puente]).') }}</p>
                <p>• {{ __('Normaliza cifrado latino (Do, Re, Mi) y corchetes ([G]Letra) al formato de acordes sobre la letra.') }}</p>
            </div>
        </div>

        <!-- Columna Derecha: Resultado, Vista Previa y Guardado -->
        <div class="xl:col-span-7">
            @if (! $procesado && $letra === '')
                <div class="bg-white dark:bg-zinc-900 border-2 border-dashed border-zinc-200 dark:border-zinc-700 rounded-xl p-10 text-center space-y-4">
                    <div class="mx-auto size-14 rounded-2xl bg-emerald-500/10 text-emerald-600 dark:text-[#1ed760] flex items-center justify-center">
                        <flux:icon.sparkles class="size-7" />
                    </div>
                    <div class="max-w-md mx-auto space-y-1.5">
                        <flux:heading size="lg">{{ __('Aquí aparecerá la canción formateada') }}</flux:heading>
                        <flux:text variant="subtle">
                            {{ __('Sube una fotografía o pega un texto a la izquierda y presiona "Detectar Letra y Acordes con IA". Podrás revisar la vista previa, ajustar cualquier detalle y guardarla directamente en tu repertorio.') }}
                        </flux:text>
                    </div>
                </div>
            @else
                <form wire:submit="guardarCancion" class="space-y-5 bg-white dark:bg-zinc-900 p-5 rounded-xl border border-zinc-200 dark:border-zinc-700 shadow-sm">
                    <div class="flex flex-wrap items-center justify-between gap-2 pb-3 border-b border-zinc-200 dark:border-zinc-700">
                        <div>
                            <flux:heading size="lg">{{ __('2. Revisar y Guardar Canción') }}</flux:heading>
                            <flux:text variant="subtle" class="text-xs">
                                {{ __('Verifica los datos detectados, ajusta el tono o edita el texto si lo necesitas.') }}
                            </flux:text>
                        </div>

                        <flux:badge color="emerald" size="sm" icon="check-circle">
                            {{ __('Formato App Listo') }}
                        </flux:badge>
                    </div>

                    <!-- Metadatos de la Canción -->
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <flux:input wire:model="titulo" label="Título de la Canción" placeholder="Ej: Cuán Grande es Él" required />
                        <flux:input wire:model="artista" label="Artista / Autor" placeholder="Ej: Miel San Marcos" />
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <flux:input wire:model="tono_original" label="Tono Original" placeholder="Ej: G, Am, F#m" />

                        <flux:select wire:model="categoria_id" label="Categoría">
                            <flux:select.option value="">{{ __('Sin categoría') }}</flux:select.option>
                            @foreach ($categorias as $cat)
                                <flux:select.option value="{{ $cat->id }}">{{ $cat->nombre }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        <flux:select wire:model="ambito" label="Ámbito">
                            <flux:select.option value="cristiano">{{ __('Cristiano') }}</flux:select.option>
                            <flux:select.option value="secular">{{ __('General / Secular') }}</flux:select.option>
                        </flux:select>
                    </div>

                    <!-- Destino (Banda y Visibilidad) -->
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 p-3.5 rounded-lg bg-zinc-50 dark:bg-zinc-800/50 border border-zinc-200 dark:border-zinc-700">
                        <flux:select wire:model="banda_id" label="Agregar al Repertorio de Banda">
                            <flux:select.option value="">{{ __('Solo catálogo global (sin banda)') }}</flux:select.option>
                            @foreach ($bandas as $banda)
                                <flux:select.option value="{{ $banda->id }}">{{ $banda->nombre }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        <div class="flex flex-col justify-center">
                            <flux:checkbox wire:model="es_publica" label="Canción pública para el catálogo" />
                            <flux:text variant="subtle" class="text-xs mt-1">
                                {{ __('Si la desmarcas, solo será visible para la banda seleccionada.') }}
                            </flux:text>
                        </div>
                    </div>

                    <!-- Visor / Editor de Letra y Acordes -->
                    <div class="space-y-3">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="inline-flex rounded-lg bg-zinc-100 dark:bg-zinc-800 p-1">
                                <button
                                    type="button"
                                    wire:click="$set('vistaResultado', 'preview')"
                                    class="inline-flex items-center gap-1.5 px-3 py-1 rounded-md text-xs font-semibold transition cursor-pointer {{ $vistaResultado === 'preview' ? 'bg-white dark:bg-zinc-700 text-zinc-900 dark:text-white shadow-xs' : 'text-zinc-600 dark:text-zinc-400 hover:text-zinc-900 dark:hover:text-white' }}"
                                >
                                    <flux:icon.eye class="size-3.5" />
                                    <span>{{ __('Vista Previa') }}</span>
                                </button>
                                <button
                                    type="button"
                                    wire:click="$set('vistaResultado', 'editar')"
                                    class="inline-flex items-center gap-1.5 px-3 py-1 rounded-md text-xs font-semibold transition cursor-pointer {{ $vistaResultado === 'editar' ? 'bg-white dark:bg-zinc-700 text-zinc-900 dark:text-white shadow-xs' : 'text-zinc-600 dark:text-zinc-400 hover:text-zinc-900 dark:hover:text-white' }}"
                                >
                                    <flux:icon.pencil-square class="size-3.5" />
                                    <span>{{ __('Editar Texto') }}</span>
                                </button>
                            </div>

                            <div class="flex items-center gap-2">
                                <!-- Transposición rápida -->
                                <div class="inline-flex items-center gap-1 bg-zinc-100 dark:bg-zinc-800 rounded-lg p-0.5 border border-zinc-200 dark:border-zinc-700">
                                    <button
                                        type="button"
                                        wire:click="transponerResultado(-1)"
                                        class="px-2 py-1 text-xs font-bold text-zinc-600 dark:text-zinc-300 hover:text-zinc-900 dark:hover:text-white cursor-pointer"
                                        title="Bajar medio tono"
                                    >
                                        -½
                                    </button>
                                    <span class="text-xs font-mono font-bold text-emerald-600 dark:text-[#1ed760] px-1">
                                        {{ $tono_original !== '' ? $tono_original : 'Tono' }}
                                    </span>
                                    <button
                                        type="button"
                                        wire:click="transponerResultado(1)"
                                        class="px-2 py-1 text-xs font-bold text-zinc-600 dark:text-zinc-300 hover:text-zinc-900 dark:hover:text-white cursor-pointer"
                                        title="Subir medio tono"
                                    >
                                        +½
                                    </button>
                                </div>

                                @if ($vistaResultado === 'preview')
                                    <flux:button
                                        type="button"
                                        variant="outline"
                                        size="xs"
                                        wire:click="toggleColumnasPreview"
                                    >
                                        {{ $columnasPreview === 2 ? __('2 Columnas') : __('1 Columna') }}
                                    </flux:button>
                                @endif
                            </div>
                        </div>

                        @if ($vistaResultado === 'preview')
                            <div class="p-4 sm:p-5 rounded-xl border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-[#121212] max-h-[540px] overflow-y-auto select-text">
                                {!! $previewHtml !!}
                            </div>
                        @else
                            <flux:textarea
                                wire:model.live.debounce.300ms="letra"
                                rows="18"
                                class="font-mono text-xs leading-relaxed"
                                placeholder="Letra y acordes en formato de la app..."
                            />
                        @endif

                        @error('letra')
                            <p class="text-xs text-red-500">{{ $message }}</p>
                        @enderror
                    </div>

                    <!-- Botones de Guardado -->
                    <div class="flex flex-col-reverse sm:flex-row sm:items-center justify-end gap-3 pt-3 border-t border-zinc-200 dark:border-zinc-700">
                        <flux:button
                            type="button"
                            variant="outline"
                            icon="plus-circle"
                            wire:click="guardarCancion(false)"
                            wire:loading.attr="disabled"
                        >
                            {{ __('Guardar y Procesar Otra') }}
                        </flux:button>

                        <flux:button
                            type="submit"
                            variant="primary"
                            icon="check"
                            wire:loading.attr="disabled"
                        >
                            {{ __('Guardar y Ver Canción') }}
                        </flux:button>
                    </div>
                </form>
            @endif
        </div>
    </div>
</div>
