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

        $model = (string) config('services.gemini.model', 'gemini-2.5-flash');
        $baseUrl = rtrim((string) config('services.gemini.base_url', 'https://generativelanguage.googleapis.com/v1beta'), '/');
        $endpoint = "{$baseUrl}/models/{$model}:generateContent";

        $response = Http::timeout(60)
            ->withHeaders([
                'x-goog-api-key' => $apiKey,
                'Content-Type' => 'application/json',
            ])
            ->post($endpoint, [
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
                    'temperature' => 0.1,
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
            ]);

        if ($response->failed()) {
            $apiMessage = (string) data_get($response->json(), 'error.message', '');

            if ($response->status() === 401 || $response->status() === 403) {
                throw new RuntimeException('La API Key de Gemini es inválida o no tiene permisos. Verifica GEMINI_API_KEY en tu archivo .env.');
            }

            if ($response->status() === 429) {
                throw new RuntimeException('Se alcanzó el límite temporal de solicitudes de Gemini. Intenta nuevamente en unos segundos.');
            }

            $detail = $apiMessage !== '' ? " ({$apiMessage})" : " (HTTP {$response->status()})";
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

    private function systemPrompt(): string
    {
        return <<<'PROMPT'
Eres un transcriptor musical experto especializado en cifrado americano y formato estilo Cifra Club.
Tu tarea es extraer y normalizar una canción desde una imagen o texto sin formato para guardarla en una app de repertorio musical.

REGLAS OBLIGATORIAS PARA EL CAMPO "letra":
1. Cifrado americano siempre: usa C, D, E, F, G, A, B con alteraciones (# o b), calidades (m, 7, maj7, sus4, add9, dim, aug) y bajos compuestos (G/B, D/F#). Si el original usa cifrado latino (Do, Re, Mi, Fa, Sol, La, Si, Do#, Solm, etc.), conviértelo siempre a cifrado americano.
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
        $letra = rtrim($letra, "\n");

        $ambito = strtolower(trim((string) ($data['ambito'] ?? 'cristiano')));
        if (! in_array($ambito, ['cristiano', 'secular'], true)) {
            $ambito = 'cristiano';
        }

        $tonoOriginal = trim((string) ($data['tono_original'] ?? ''));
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
