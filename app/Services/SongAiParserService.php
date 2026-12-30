<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class SongAiParserService
{
    public function isConfigured(): bool
    {
        return ! empty(config('services.gemini.api_key'));
    }

    /**
     * Analiza un texto sin formato con letra y acordes usando Google Gemini y lo convierte al formato de la app.
     *
     * @param  array<int, string>  $categoriasDisponibles
     * @return array{titulo: string, artista: string, tono_original: string, ambito: string, categoria_sugerida: string, letra: string}
     */
    public function parseFromText(string $texto, array $categoriasDisponibles = []): array
    {
        $texto = trim($texto);

        if ($texto === '') {
            throw new RuntimeException('Debes ingresar un texto para analizar.');
        }

        $prompt = "Analiza el siguiente texto de canción y conviértelo exactamente al formato solicitado:\n\n".$texto;
        $prompt = $this->appendCategoriesHint($prompt, $categoriasDisponibles);

        return $this->callGemini([
            ['text' => $prompt],
        ]);
    }

    /**
     * Analiza una imagen (foto de partitura, hoja impresa, cuaderno o captura) usando Google Gemini Vision.
     *
     * @param  array<int, string>  $categoriasDisponibles
     * @return array{titulo: string, artista: string, tono_original: string, ambito: string, categoria_sugerida: string, letra: string}
     */
    public function parseFromImage(
        string $binaryContents,
        string $mimeType,
        ?string $notasAdicionales = null,
        array $categoriasDisponibles = [],
    ): array {
        if ($binaryContents === '') {
            throw new RuntimeException('La imagen seleccionada está vacía o no se pudo leer.');
        }

        $prompt = 'Transcribe con máxima precisión la letra, los acordes y las secciones de la canción que aparece en esta imagen, y devuélvela en el formato exacto de la aplicación.';

        if (! empty(trim((string) $notasAdicionales))) {
            $prompt .= "\n\nIndicaciones adicionales del usuario: ".trim((string) $notasAdicionales);
        }

        $prompt = $this->appendCategoriesHint($prompt, $categoriasDisponibles);

        return $this->callGemini([
            [
                'inline_data' => [
                    'mime_type' => $mimeType,
                    'data' => base64_encode($binaryContents),
                ],
            ],
            [
                'text' => $prompt,
            ],
        ]);
    }

    /**
     * @param  array<int, string>  $categoriasDisponibles
     */
    private function appendCategoriesHint(string $prompt, array $categoriasDisponibles): string
    {
        if (empty($categoriasDisponibles)) {
            return $prompt;
        }

        return $prompt."\n\nCategorías disponibles en la app (elige una coincidencia exacta para categoria_sugerida si aplica, o deja vacío): ".implode(', ', $categoriasDisponibles);
    }

    /**
     * @param  array<int, array<string, mixed>>  $parts
     * @return array{titulo: string, artista: string, tono_original: string, ambito: string, categoria_sugerida: string, letra: string}
     */
    private function callGemini(array $parts): array
    {
        $apiKey = (string) config('services.gemini.api_key');

        if ($apiKey === '') {
            throw new RuntimeException('La API Key de Google Gemini no está configurada. Agrega GEMINI_API_KEY en tu archivo .env.');
        }

        $primaryModel = trim((string) config('services.gemini.model', 'gemini-3.5-flash-lite'));
        $fallbackModels = config('services.gemini.fallback_models', ['gemini-3.8-flash']);

        if (is_string($fallbackModels)) {
            $fallbackModels = array_filter(array_map('trim', explode(',', $fallbackModels)));
        }

        $modelsToTry = array_values(array_unique(array_filter([
            $primaryModel !== '' ? $primaryModel : 'gemini-3.5-flash-lite',
            ...(is_array($fallbackModels) ? $fallbackModels : []),
        ])));

        $baseUrl = rtrim((string) config('services.gemini.base_url', 'https://generativelanguage.googleapis.com/v1beta'), '/');
        $payload = $this->buildPayload($parts);

        $response = null;

        foreach ($modelsToTry as $index => $model) {
            $endpoint = "{$baseUrl}/models/{$model}:generateContent";

            $response = Http::timeout(60)
                ->withHeaders([
                    'x-goog-api-key' => $apiKey,
                    'Content-Type' => 'application/json',
                ])
                ->post($endpoint, $payload);

            if ($response->successful()) {
                break;
            }

            $isRetryableOnFallback = in_array($response->status(), [404, 500, 502, 503, 504], true);
            $hasMoreModels = $index < count($modelsToTry) - 1;

            if (! $isRetryableOnFallback || ! $hasMoreModels) {
                break;
            }
        }

        if ($response === null || $response->failed()) {
            $status = $response?->status() ?? 0;
            $apiMessage = (string) data_get($response?->json(), 'error.message', '');

            if ($status === 401 || $status === 403) {
                throw new RuntimeException('La API Key de Gemini es inválida o no tiene permisos. Verifica GEMINI_API_KEY en tu archivo .env.');
            }

            if ($status === 429) {
                throw new RuntimeException('Se alcanzó el límite temporal de solicitudes de Gemini. Intenta nuevamente en unos segundos.');
            }

            if ($status === 503) {
                throw new RuntimeException('El servicio de Gemini está con alta demanda en este momento. Intenta nuevamente en unos segundos.');
            }

            $detail = $apiMessage !== '' ? " ({$apiMessage})" : " (HTTP {$status})";
            throw new RuntimeException('No se pudo procesar la canción con Gemini'.$detail);
        }

        $rawText = (string) data_get($response->json(), 'candidates.0.content.parts.0.text', '');

        if (trim($rawText) === '') {
            throw new RuntimeException('Gemini no devolvió contenido legible. Intenta con una imagen más nítida o revisa el texto.');
        }

        $cleanedJson = preg_replace('/^```(?:json)?\s*|\s*```$/s', '', trim($rawText));
        $decoded = json_decode((string) $cleanedJson, true);

        if (! is_array($decoded)) {
            throw new RuntimeException('La respuesta de Gemini no tuvo un formato JSON válido. Intenta nuevamente.');
        }

        return $this->normalizeResult($decoded);
    }

    /**
     * @param  array<int, array<string, mixed>>  $parts
     * @return array<string, mixed>
     */
    private function buildPayload(array $parts): array
    {
        return [
            'system_instruction' => [
                'parts' => [
                    ['text' => $this->systemPrompt()],
                ],
            ],
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => $parts,
                ],
            ],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'responseSchema' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'titulo' => [
                            'type' => 'STRING',
                            'description' => 'Título de la canción sin adornos ni prefijos',
                        ],
                        'artista' => [
                            'type' => 'STRING',
                            'description' => 'Nombre del artista o autor si aparece, o cadena vacía',
                        ],
                        'tono_original' => [
                            'type' => 'STRING',
                            'description' => 'Tonalidad principal en cifrado americano (ej: G, C, Am, F#m, Bb)',
                        ],
                        'ambito' => [
                            'type' => 'STRING',
                            'enum' => ['cristiano', 'secular'],
                            'description' => 'Ámbito musical detectado según la letra',
                        ],
                        'categoria_sugerida' => [
                            'type' => 'STRING',
                            'description' => 'Nombre exacto de la categoría sugerida de la lista provista, o cadena vacía',
                        ],
                        'letra' => [
                            'type' => 'STRING',
                            'description' => 'Letra completa con acordes arriba de cada línea estilo Cifra Club y encabezados de sección entre corchetes',
                        ],
                    ],
                    'required' => ['titulo', 'artista', 'tono_original', 'ambito', 'categoria_sugerida', 'letra'],
                ],
            ],
        ];
    }

    private function systemPrompt(): string
    {
        return <<<'PROMPT'
Eres un transcriptor musical experto especializado en cifrado americano y formato estilo Cifra Club.
Tu tarea es extraer y normalizar una canción desde una imagen o texto sin formato para guardarla en una app de repertorio musical.

REGLAS OBLIGATORIAS PARA EL CAMPO "letra":
1. Cifrado americano siempre (OBLIGATORIO, SIN EXCEPCIONES): convierte TODOS los acordes en cifrado latino a cifrado americano: DO -> C, RE -> D, MI -> E, FA -> F, SOL -> G, LA -> A, SI -> B (incluyendo alteraciones y sufijos: DOm -> Cm, MIm -> Em, LAm -> Am, FA#m -> F#m, SIb -> Bb, SOL/SI -> G/B, DO-SOL -> C - G, FA - SOL -> F - G, DO-DOm -> C - Cm). NUNCA dejes ningún acorde escrito como DO, RE, MI, FA, SOL, LA o SI en el resultado.
2. Formato de acordes sobre la letra (estilo Cifra Club):
   - Coloca los acordes en la línea inmediatamente superior a la línea de letra correspondiente.
   - Usa espacios en blanco precisos para alinear cada acorde exactamente encima de la sílaba o palabra donde cambia.
   - NUNCA devuelvas acordes entre corchetes dentro de la letra (como [G]Dios). Si el texto de entrada usa corchetes [G]Dios [D]es fiel, sepáralos en dos líneas: la línea superior con los acordes alineados por espacios y la línea inferior con la letra limpia.
3. Encabezados de sección:
   - Usa corchetes en su propia línea: [Intro], [Estrofa 1], [Estrofa 2], [Pre-Coro], [Coro], [Puente], [Solo], [Interludio], [Final].
   - Para secciones instrumentales o intros puedes incluir los acordes en la misma línea (ej: "[Intro] G  D  Em  C") o en la línea siguiente.
   - Deja una línea en blanco entre cada sección.
4. Fidelidad:
   - No inventes versos ni acordes que no existan en el original.
   - Si el original es solo letra sin acordes, devuelve la letra limpia organizada en secciones.
   - Si hay texto irrelevante (números de página, fechas, marcas de agua, botones de capturas de pantalla), ignóralo.
5. Metadatos:
   - "titulo": título limpio de la canción.
   - "artista": autor o intérprete si está presente; si no aparece, devuelve "".
   - "tono_original": tonalidad principal en cifrado americano (ej: "G", "Am", "C", "F#m"). Si no viene explícita, infiérela de los acordes principales.
   - "ambito": "cristiano" si es música cristiana/adoración/alabanza/himno, o "secular" en caso contrario.
   - "categoria_sugerida": devuelve el nombre exacto de una de las categorías disponibles si encaja claramente, o "" si no aplica.
PROMPT;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{titulo: string, artista: string, tono_original: string, ambito: string, categoria_sugerida: string, letra: string}
     */
    private function normalizeResult(array $data): array
    {
        $letra = str_replace(["\r\n", "\r"], "\n", (string) ($data['letra'] ?? ''));
        $letra = ChordTransposer::normalizarAcordesLatinos(rtrim($letra, "\n"));

        $ambito = strtolower(trim((string) ($data['ambito'] ?? 'cristiano')));
        if (! in_array($ambito, ['cristiano', 'secular'], true)) {
            $ambito = 'cristiano';
        }

        $tonoOriginal = ChordTransposer::normalizarTono((string) ($data['tono_original'] ?? ''));
        if (strlen($tonoOriginal) > 10) {
            $tonoOriginal = substr($tonoOriginal, 0, 10);
        }

        return [
            'titulo' => trim((string) ($data['titulo'] ?? '')),
            'artista' => trim((string) ($data['artista'] ?? '')),
            'tono_original' => $tonoOriginal,
            'ambito' => $ambito,
            'categoria_sugerida' => trim((string) ($data['categoria_sugerida'] ?? '')),
            'letra' => $letra,
        ];
    }
}
