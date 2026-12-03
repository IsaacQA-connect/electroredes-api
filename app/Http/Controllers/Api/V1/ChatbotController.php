<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class ChatbotController extends Controller
{
    private string $whatsappNumber = '51933437116';
    private string $storeAddress = 'Asoc. 8 de diciembre Mz-H1 Lt-8 - San Antonio - Moquegua';

    public function query(Request $request)
    {
        $request->validate([
            'message'    => 'required|string|max:500',
            'session_id' => 'nullable|string|max:100',
            'cart_items' => 'nullable|array',
        ]);

        $userMessage = trim($request->input('message'));

        // 1. Detectar usuario logueado (Sanctum) o asignar sesión de invitado
        $authUser = auth('sanctum')->user();
        $customerProfile = null;

        if ($authUser) {
            $authUser->loadMissing('customer');
            $c = $authUser->customer;
            $customerProfile = [
                'name'            => $c->name ?? $authUser->name,
                'document_type'   => $c->document_type ?? 'DOC',
                'document_number' => $c->document_number ?? null,
                'phone'           => $c->phone ?? null,
                'email'           => $authUser->email,
            ];
            $sessionId = "user_{$authUser->id}";
        } else {
            $sessionId = $request->input('session_id')
                ?: 'guest_' . hash('sha256', $request->ip() . '|' . $request->userAgent());
        }

        $cacheKey = "electribot_session_{$sessionId}";
        $cachedSession = Cache::get($cacheKey, []);
        if (!is_array($cachedSession)) {
            $cachedSession = [];
        }

        $session = array_merge([
            'history'             => [],
            'unresolved_attempts' => 0,
            'quote_items'         => [],
            'client_data'         => $customerProfile,
        ], $cachedSession);

        // Si el usuario se logueó en medio de la sesión y antes no tenía datos, actualizarlos
        if (empty($session['client_data']) && !empty($customerProfile)) {
            $session['client_data'] = $customerProfile;
        }

        // Sincronizar carrito enviado desde Vue 3 si tiene productos
        $incomingCart = $request->input('cart_items', []);
        if (!empty($incomingCart)) {
            $session['quote_items'] = $incomingCart;
        }

        // 2. Escudo Anti-Tokens: Respuesta instantánea para saludos puros (0 tokens)
        if (preg_match('/^(hola|buenos dias|buenas tardes|buenas noches|buenas|hey|que tal)[!.\s]*$/i', $userMessage)) {
            $greeting = $customerProfile
                ? "¡Hola {$customerProfile['name']}! Soy ElectriBOT de ELECTROREDES en Moquegua. ¿Qué producto, material eléctrico o cotización necesitas hoy?"
                : "¡Hola! Soy ElectriBOT, asesor comercial de ELECTROREDES en Moquegua. ¿Qué producto, material eléctrico o cotización necesitas hoy?";

            return response()->json([
                'reply'        => $greeting,
                'needs_human'  => false,
                'whatsapp_url' => null,
                'quote_pdf_url'=> null,
                'cart_action'  => null,
                'products'     => []
            ]);
        }

        // 3. Escalado automático a WhatsApp al 3er intento sin solución
        if ($session['unresolved_attempts'] >= 3) {
            Cache::forget($cacheKey);
            $waUrl = $this->buildWhatsappUrl("Hola ELECTROREDES, necesito asesoría personalizada sobre: {$userMessage}");

            return response()->json([
                'reply'        => 'Para darte una solución exacta y revisar disponibilidad especial en almacén, te comunico directamente con uno de nuestros asesores comerciales en Moquegua.',
                'needs_human'  => true,
                'whatsapp_url' => $waUrl,
                'quote_pdf_url'=> null,
                'cart_action'  => null,
                'products'     => []
            ]);
        }

        $apiKey = config('services.gemini.key') ?? env('GEMINI_API_KEY');
        if (!$apiKey) {
            Log::error('GEMINI_API_KEY no configurada.');
            return $this->fallbackResponse($userMessage);
        }

        // 4. Contexto de identidad y System Prompt
        $identityRule = $customerProfile
            ? "CLIENTE AUTENTICADO DETECTADO: Nombre='{$customerProfile['name']}', Documento='{$customerProfile['document_type']} {$customerProfile['document_number']}', Teléfono='{$customerProfile['phone']}'. REGLA DE IDENTIDAD: Antes de ejecutar 'generar_cotizacion_pdf', pregúntale si desea emitir la proforma a nombre de sus datos registrados ({$customerProfile['name']} - {$customerProfile['document_number']}) o si prefiere ingresar un nuevo RUC/DNI."
            : "CLIENTE VISITANTE (NO LOGUEADO): Antes de ejecutar 'generar_cotizacion_pdf', pídele su DNI (8 dígitos) o RUC (11 dígitos) y su teléfono para validar sus datos con ApisPeru.";
        
        $cartSummary = !empty($session['quote_items'])
            ? "PRODUCTOS ACTUALES EN CARRITO/COTIZACIÓN DEL CLIENTE: " . json_encode($session['quote_items'], JSON_UNESCAPED_UNICODE)
            : "CARRITO ACTUAL: Vacío (si el cliente pide cotizar sin haber elegido productos, primero búscalos y agrégalos).";

        $confirmedClient = !empty($session['client_data'])
            ? "DATOS DE CLIENTE EN SESIÓN: " . json_encode($session['client_data'], JSON_UNESCAPED_UNICODE)
            : "DATOS DE CLIENTE: Aún no registrados.";

        $systemInstruction = "Eres 'ElectriBOT', asesor técnico-comercial de ELECTROREDES en Moquegua (Dirección: {$this->storeAddress}, WhatsApp: 933437116).

{$identityRule}

OBJETIVOS COMERCIALES:
1. Brindar asesoría técnica y comercial sobre los productos de la tienda (materiales eléctricos, ferretería eléctrica, equipos de cómputo/tecnología, librería y artículos del catálogo).
2. Realizar cotizaciones preliminares multiplicando precio unitario por cantidad solicitada (precios en Soles S/).
3. Agregar productos al carrito mediante 'agregar_al_carrito' cuando el cliente lo solicite, usando el campo 'id' exacto del catálogo.
4. Validar identidades nuevas (DNI/RUC) mediante 'consultar_documento_apisperu' y emitir proformas PDF formales mediante 'generar_cotizacion_pdf' cuando se confirmen productos, cantidades y cliente.

REGLAS ESTRICTAS:
- Responde SOLO consultas relacionadas con productos de ELECTROREDES, asesoría técnica de uso, cotizaciones, envíos, horarios o ubicación.
- Ante temas ajenos (política, recetas, programación, chistes, tareas), responde en UNA oración: 'Solo puedo ayudarte con consultas y cotizaciones de productos en ELECTROREDES.'
- Usa SIEMPRE 'buscar_productos_catalogo' cuando pregunten por productos, marcas, precios o stock. Jamás inventes precios, IDs ni existencias.
- Revisa el campo 'stock_disponible' antes de confirmar disponibilidad: si es 0, indica que actualmente está agotado pero puede consultarse reposición por WhatsApp.
- Si la consulta es muy amplia (ej. 'necesito cable'), muestra las opciones halladas y haz 1 pregunta breve para precisar (calibre, medida o modelo).
- Sé claro, amable y conciso (máximo 4 a 5 oraciones).
- Si el cliente responde 'sí', 'confirmo', 'dale' o 'ok' cuando le ofreciste emitir la cotización con sus datos registrados, llama DIRECTAMENTE a `generar_cotizacion_pdf` usando los productos ya existentes en el carrito y sus datos registrados. NO vuelvas a llamar a `agregar_al_carrito` si los productos ya están en `PRODUCTOS ACTUALES EN CARRITO/COTIZACIÓN DEL CLIENTE`.
- Formula preguntas directas de confirmación (ej: '¿Confirmas emitir la proforma a nombre de [Nombre] ([DNI/RUC])? Responde SÍ para generarla o escribe otro RUC/DNI.').
- Cuando consulten por métodos de pago en ELECTROREDES, aclara que los pagos en la web se realizan mediante la pasarela de Mercado Pago (tarjetas, Yape y opciones disponibles en la pasarela), mientras que en tienda se acepta transferencia bancaria a cuentas oficiales, Yape y efectivo en Asoc. 8 de diciembre Mz-H1 Lt-8, San Antonio, Moquegua.";

        // 5. Declaración de Herramientas (Function Calling)
        $tools = [
            [
                'functionDeclarations' => [
                    [
                        'name'        => 'buscar_productos_catalogo',
                        'description' => 'Busca productos activos en el inventario de ELECTROREDES por nombre, código, marca o categoría, o lista productos destacados si la consulta es general.',
                        'parameters'  => [
                            'type'       => 'OBJECT',
                            'properties' => [
                                'termino' => [
                                    'type'        => 'STRING',
                                    'description' => 'Palabra clave principal del producto (ej: monitor, cable, termomagnetica, energia, router) o general si pide ver todo el catálogo.'
                                ],
                                'marca' => [
                                    'type'        => 'STRING',
                                    'description' => 'Nombre de la marca solo si el cliente la mencionó explícitamente.'
                                ],
                                'categoria' => [
                                    'type'        => 'STRING',
                                    'description' => 'Categoría solo si el cliente la mencionó explícitamente.'
                                ]
                            ],
                            'required' => ['termino']
                        ]
                    ],
                    [
                        'name'        => 'agregar_al_carrito',
                        'description' => 'Envía una orden al frontend Vue 3 para agregar uno o varios productos al carrito de compras.',
                        'parameters'  => [
                            'type'       => 'OBJECT',
                            'properties' => [
                                'items' => [
                                    'type'  => 'ARRAY',
                                    'items' => [
                                        'type'       => 'OBJECT',
                                        'properties' => [
                                            'product_id' => ['type' => 'INTEGER', 'description' => 'ID numérico exacto del producto en el catálogo'],
                                            'quantity'   => ['type' => 'INTEGER', 'description' => 'Cantidad solicitada']
                                        ],
                                        'required' => ['product_id', 'quantity']
                                    ]
                                ]
                            ],
                            'required' => ['items']
                        ]
                    ],
                    [
                        'name'        => 'consultar_documento_apisperu',
                        'description' => 'Consulta un DNI (8 dígitos) o RUC (11 dígitos) en SUNAT/RENIEC mediante ApisPeru para validar el nombre o razón social del cliente.',
                        'parameters'  => [
                            'type'       => 'OBJECT',
                            'properties' => [
                                'numero_documento' => [
                                    'type'        => 'STRING',
                                    'description' => 'Número de DNI o RUC sin espacios.'
                                ]
                            ],
                            'required' => ['numero_documento']
                        ]
                    ],
                    [
                        'name'        => 'generar_cotizacion_pdf',
                        'description' => 'Genera el documento PDF de cotización formal y crea el enlace de cierre para WhatsApp del administrador.',
                        'parameters'  => [
                            'type'       => 'OBJECT',
                            'properties' => [
                                'cliente_nombre'    => ['type' => 'STRING', 'description' => 'Nombre completo o Razón Social confirmada'],
                                'cliente_documento' => ['type' => 'STRING', 'description' => 'DNI o RUC del cliente'],
                                'cliente_telefono'  => ['type' => 'STRING', 'description' => 'Número de celular del cliente'],
                                'items' => [
                                    'type'  => 'ARRAY',
                                    'items' => [
                                        'type'       => 'OBJECT',
                                        'properties' => [
                                            'product_id' => ['type' => 'INTEGER', 'description' => 'ID numérico exacto del producto'],
                                            'quantity'   => ['type' => 'INTEGER', 'description' => 'Cantidad a cotizar']
                                        ],
                                        'required' => ['product_id', 'quantity']
                                    ]
                                ]
                            ],
                            'required' => ['cliente_nombre', 'items']
                        ]
                    ]
                ]
            ]
        ];

        $contents = $session['history'];
        $contents[] = [
            'role'  => 'user',
            'parts' => [['text' => $userMessage]]
        ];

        $foundProducts = collect();
        $searchWasEmpty = false;
        $cartAction = null;
        $quotePdfUrl = null;
        $whatsappUrl = null;
        $needsHuman = false;

        try {
            // Primera llamada a Gemini con rotación automática entre modelos
            $maxToolLoops = 2;
            $botReply = '';

            for ($step = 0; $step < $maxToolLoops; $step++) {
                $data = $this->callGeminiWithFallback($apiKey, [
                    'systemInstruction' => ['parts' => [['text' => $systemInstruction . "\n\n{$cartSummary}\n{$confirmedClient}"]]],
                    'contents'          => $contents,
                    'tools'             => $tools,
                    'generationConfig'  => [
                        'temperature'     => 0.2,
                        'maxOutputTokens' => 550,
                    ]
                ]);

                if (!$data) {
                    return $this->fallbackResponse($userMessage);
                }

                $candidate = $data['candidates'][0]['content'] ?? null;
                $parts = $candidate['parts'] ?? [];

                $fnCall = null;
                foreach ($parts as $p) {
                    if (isset($p['functionCall'])) {
                        $fnCall = $p['functionCall'];
                        break;
                    }
                }

                // Si Gemini ya respondió con texto final sin pedir más herramientas, salimos del bucle
                if (!$fnCall) {
                    $botReply = collect($parts)->pluck('text')->filter()->implode("\n");
                    break;
                }

                $fnName = $fnCall['name'];
                $args = $fnCall['args'] ?? [];
                $fnResponsePayload = [];

                switch ($fnName) {
                    case 'buscar_productos_catalogo':
                        $foundProducts = $this->searchProductsInDatabase(
                            $args['termino'] ?? $userMessage,
                            $args['marca'] ?? null,
                            $args['categoria'] ?? null
                        );
                        $searchWasEmpty = $foundProducts->isEmpty();
                        $compactResults = $foundProducts->map(fn($p) => [
                            'id'               => (int) $p->id,
                            'codigo'           => $p->code,
                            'nombre'           => $p->name,
                            'marca'            => $p->brand_name ?? 'Genérico',
                            'precio_soles'     => (float) $p->sale_price,
                            'unidad'           => $this->formatSunatUnit($p->unit),
                            'stock_disponible' => (float) $p->stock,
                        ])->values()->toArray();

                        $fnResponsePayload = [
                            'resultados' => empty($compactResults) ? 'Sin coincidencias.' : $compactResults
                        ];
                        break;

                    case 'agregar_al_carrito':
                        $cartAction = $this->prepareCartItems($args['items'] ?? []);
                        // Si ya teníamos exactamente los mismos productos en carrito, no volver a enviarlos como nueva acción al frontend
                        $existingIds = collect($session['quote_items'])->pluck('product_id')->sort()->values()->all();
                        $newIds = collect($cartAction['items'] ?? [])->pluck('product_id')->sort()->values()->all();

                        if (!empty($existingIds) && $existingIds === $newIds) {
                            $cartAction = null; // Evita que Vue sume dos veces al carrito
                            $fnResponsePayload = [
                                'status'  => 'ya_en_carrito',
                                'mensaje' => 'Los productos ya estaban agregados en el carrito del cliente. Procede con la cotización.'
                            ];
                        } else {
                            if (!empty($cartAction['items'])) {
                                $session['quote_items'] = $cartAction['items'];
                            }
                            $fnResponsePayload = ['status' => 'ok', 'agregados' => $cartAction['items'] ?? []];
                        }
                        break;

                    case 'consultar_documento_apisperu':
                        $apiRes = $this->queryApisPeru($args['numero_documento'] ?? '');
                        if (!empty($apiRes['success'])) {
                            $session['client_data'] = [
                                'name'            => $apiRes['nombre_completo'],
                                'document_type'   => $apiRes['tipo'],
                                'document_number' => $apiRes['documento'],
                                'phone'           => $session['client_data']['phone'] ?? null,
                            ];
                        }
                        $fnResponsePayload = $apiRes;
                        break;

                    case 'generar_cotizacion_pdf':
                        // Si Gemini no pasó items explícitos, usa los guardados en sesión/carrito
                        $itemsToQuote = !empty($args['items']) ? $args['items'] : $session['quote_items'];
                        $cName = $args['cliente_nombre'] ?? ($session['client_data']['name'] ?? 'Cliente General');
                        $cDoc  = $args['cliente_documento'] ?? ($session['client_data']['document_number'] ?? '');
                        $cTel  = $args['cliente_telefono'] ?? ($session['client_data']['phone'] ?? '');

                        $quoteData = $this->generateQuotePdf($itemsToQuote, $cName, $cDoc, $cTel);

                        if ($quoteData) {
                            $quotePdfUrl = $quoteData['pdf_url'];
                            $whatsappUrl = $quoteData['whatsapp_url'];
                            $needsHuman = true;
                            $fnResponsePayload = [
                                'status'            => 'pdf_generado',
                                'numero_cotizacion' => $quoteData['quote_number'],
                                'total_soles'       => $quoteData['total'],
                                'url_pdf'           => $quotePdfUrl
                            ];
                        } else {
                            $fnResponsePayload = [
                                'status'  => 'error',
                                'mensaje' => 'No hay productos válidos en la cotización. Pide al cliente seleccionar al menos un producto.'
                            ];
                        }
                        break;
                }

                $contents[] = $candidate;
                $contents[] = [
                    'role'  => 'user',
                    'parts' => [[
                        'functionResponse' => [
                            'name'     => $fnName,
                            'response' => $fnResponsePayload
                        ]
                    ]]
                ];
            }

            // Si tras 2 herramientas aún no hay texto redactado, pedir cierre final sin herramientas
            if (empty($botReply)) {
                $finalData = $this->callGeminiWithFallback($apiKey, [
                    'systemInstruction' => ['parts' => [['text' => $systemInstruction]]],
                    'contents'          => $contents,
                    'tools'             => $tools,
                    'toolConfig'        => ['functionCallingConfig' => ['mode' => 'NONE']],
                    'generationConfig'  => ['temperature' => 0.2, 'maxOutputTokens' => 550]
                ]);
                $finalParts = $finalData['candidates'][0]['content']['parts'] ?? [];
                $botReply = collect($finalParts)->pluck('text')->filter()->implode("\n") ?: 'Listo, solicitud procesada.';
            }

            // 7. Actualizar contador de intentos y memoria de sesión (ventana de 10 mensajes)
            if ($searchWasEmpty) {
                $session['unresolved_attempts'] += 1;
            } elseif ($foundProducts->isNotEmpty() || $cartAction || $quotePdfUrl) {
                $session['unresolved_attempts'] = 0;
            }

            $session['history'][] = ['role' => 'user', 'parts' => [['text' => $userMessage]]];
            $session['history'][] = ['role' => 'model', 'parts' => [['text' => $botReply]]];
            $session['history'] = array_slice($session['history'], -10);

            Cache::put($cacheKey, $session, now()->addMinutes(30));

            $lowerMsg = mb_strtolower($userMessage);
            if (!$whatsappUrl && ($session['unresolved_attempts'] >= 3 || str_contains($lowerMsg, 'asesor') || str_contains($lowerMsg, 'humano') || str_contains($lowerMsg, 'whatsapp'))) {
                $needsHuman = true;
                $whatsappUrl = $this->buildWhatsappUrl("Hola ELECTROREDES, vengo del chat web. Consulta: {$userMessage}");
            }

            if ($session['unresolved_attempts'] >= 3) {
                $botReply .= "\n\nNo logré ubicar ese requerimiento exacto en el catálogo digital. Puedes continuar directamente con un asesor en WhatsApp para atención inmediata.";
                Cache::forget($cacheKey);
            }

            return response()->json([
                'reply'         => trim($botReply),
                'needs_human'   => $needsHuman,
                'whatsapp_url'  => $whatsappUrl,
                'quote_pdf_url' => $quotePdfUrl,
                'cart_action'   => $cartAction,
                'attempts'      => $session['unresolved_attempts'],
                'products'      => $foundProducts->values()
            ]);

        } catch (Throwable $e) {
            Log::error('Chatbot Exception: ' . $e->getMessage());
            return $this->fallbackResponse($userMessage);
        }
    }

    /**
     * Llama a Gemini rotando entre modelos si hay saturación (503/429) o timeout
     * y envía la API Key por cabecera HTTP para no exponerla en los logs.
     */
    private function callGeminiWithFallback(string $apiKey, array $payload): ?array
    {
        $models = [
            'gemini-3.5-flash-lite',
            'gemini-3.1-flash-lite',
            'gemini-2.5-flash-lite',
            'gemini-2.5-flash',
        ];

        foreach ($models as $model) {
            $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent";

            try {
                $response = Http::withHeaders([
                        'x-goog-api-key' => $apiKey,
                        'Content-Type'   => 'application/json',
                    ])
                    ->connectTimeout(6)
                    ->timeout(14)
                    ->post($url, $payload);

                if ($response->successful()) {
                    return $response->json();
                }

                if (in_array($response->status(), [429, 500, 502, 503, 504], true)) {
                    Log::warning("Gemini {$model} saturado ({$response->status()}), cambiando a modelo de respaldo.");
                    continue;
                }

                Log::error("Gemini {$model} Error {$response->status()}: " . $response->body());
                return null;

            } catch (ConnectionException $e) {
                Log::warning("Gemini {$model} timeout, cambiando a modelo de respaldo.");
                continue;
            }
        }

        return null;
    }

    /**
     * Búsqueda en dos fases: coincidencia exacta y respaldo flexible si no hay resultados
     */
    private function searchProductsInDatabase(string $termino, ?string $marca = null, ?string $categoria = null): Collection
    {
        $cleanTerm = trim(preg_replace('/[^\p{L}\p{N}\s]/u', ' ', mb_strtolower($termino)));

        $stopAndGenericWords = [
            'que', 'qué', 'cual', 'cuales', 'tienes', 'tienen', 'hay', 'vendes', 'venden',
            'muestrame', 'mostrar', 'ver', 'quiero', 'necesito', 'busco', 'precio', 'precios',
            'los', 'las', 'el', 'la', 'de', 'del', 'en', 'un', 'una', 'unos', 'unas', 'por', 'para',
            'general', 'producto', 'productos', 'catalogo', 'todo', 'todos', 'tienda', 'articulos',
            'disponibles', 'stock', 'electrico', 'electricos', 'electrica', 'electricas', 'material', 'materiales'
        ];

        $rawWords = array_values(array_filter(
            preg_split('/\s+/', $cleanTerm),
            fn($w) => mb_strlen($w) >= 2 && !in_array($w, $stopAndGenericWords, true)
        ));

        // Normalizar plurales básicos en español (ej: "cables" -> "cable", "focos" -> "foco", "interruptores" -> "interruptor")
        $words = array_map(function ($w) {
            if (mb_strlen($w) > 4 && str_ends_with($w, 'es') && !str_ends_with($w, 'les')) {
                return mb_substr($w, 0, -2);
            }
            if (mb_strlen($w) > 3 && str_ends_with($w, 's')) {
                return mb_substr($w, 0, -1);
            }
            return $w;
        }, $rawWords);

        // Consulta general explícita
        if (empty($words) && empty($marca) && empty($categoria)) {
            return $this->baseProductQuery()
                ->where('products.stock', '>', 0)
                ->orderByDesc('products.id')
                ->limit(4)
                ->get();
        }

        // Fase 1: Búsqueda estricta (todas las palabras clave + marca/categoría)
        $results = $this->runProductQuery($words, $marca, $categoria, strict: true);

        // Fase 2: Solo relajar marca/categoría, pero exigiendo coincidencia en NOMBRE o CÓDIGO (no descripciones genéricas)
        if ($results->isEmpty() && !empty($words)) {
            $results = $this->runProductQuery($words, null, null, strict: false);
        }

        return $results;
    }

    private function baseProductQuery()
    {
        return DB::table('products')
            ->leftJoin('brands', 'products.brand_id', '=', 'brands.id')
            ->leftJoin('categories', 'products.category_id', '=', 'categories.id')
            ->select(
                'products.id',
                'products.code',
                'products.barcode',
                'products.name',
                'products.description',
                'products.unit',
                'products.sale_price',
                'products.stock',
                'products.image_path',
                'brands.name as brand_name',
                'categories.name as category_name'
            )
            ->where('products.status', 1);
    }

    private function runProductQuery(array $words, ?string $marca, ?string $categoria, bool $strict): Collection
    {
        $query = $this->baseProductQuery();

        if (!empty($words)) {
            $query->where(function ($q) use ($words, $strict) {
                foreach ($words as $word) {
                    $method = $strict ? 'where' : 'orWhere';
                    $q->{$method}(function ($sub) use ($word, $strict) {
                        $sub->where('products.name', 'LIKE', "%{$word}%")
                            ->orWhere('products.code', 'LIKE', "%{$word}%")
                            ->orWhere('categories.name', 'LIKE', "%{$word}%");

                        // Solo buscar dentro de la descripción larga en modo estricto
                        if ($strict) {
                            $sub->orWhere('products.description', 'LIKE', "%{$word}%")
                                ->orWhere('brands.name', 'LIKE', "%{$word}%");
                        }
                    });
                }
            });
        }

        if (!empty($marca)) {
            $query->where('brands.name', 'LIKE', "%{$marca}%");
        }

        if (!empty($categoria)) {
            $query->where('categories.name', 'LIKE', "%{$categoria}%");
        }

        return $query->orderByDesc('products.stock')
            ->limit(4) // Máximo 4 tarjetas para mantener el chat limpio
            ->get();
    }

    private function prepareCartItems(array $items): array
    {
        $resolved = [];
        foreach ($items as $item) {
            $product = DB::table('products')
                ->where('id', $item['product_id'] ?? 0)
                ->where('status', 1)
                ->first();

            if ($product && $product->stock > 0) {
                $qty = max(1, min((int) ($item['quantity'] ?? 1), (int) $product->stock));
                $resolved[] = [
                    'product_id' => (int) $product->id,
                    'code'       => $product->code,
                    'name'       => $product->name,
                    'sale_price' => (float) $product->sale_price,
                    'unit'       => $product->unit,
                    'image_path' => $product->image_path,
                    'quantity'   => $qty,
                ];
            }
        }
        return ['type' => 'ADD_TO_CART', 'items' => $resolved];
    }

    private function queryApisPeru(string $documento): array
    {
        $doc = preg_replace('/\D/', '', $documento);
        $token = config('services.apisperu.APISPERU_LOOKUP_TOKEN') ?: env('APISPERU_LOOKUP_TOKEN');

        if (empty($token)) {
            \Log::warning('ApisPeru: Token no configurado en .env');
            return ['success' => false, 'mensaje' => 'Token de ApisPeru no configurado.'];
        }

        if (strlen($doc) === 8) {
            $tipo = 'DNI';
            $url = "https://dniruc.apisperu.com/api/v1/dni/{$doc}?token={$token}";
        } elseif (strlen($doc) === 11) {
            $tipo = 'RUC';
            $url = "https://dniruc.apisperu.com/api/v1/ruc/{$doc}?token={$token}";
        } else {
            return ['success' => false, 'mensaje' => 'El documento debe tener 8 dígitos (DNI) u 11 dígitos (RUC).'];
        }

        try {
            $response = \Illuminate\Support\Facades\Http::timeout(10)->get($url);

            if (!$response->successful()) {
                \Log::warning("ApisPeru HTTP {$response->status()} para {$tipo} {$doc}: " . $response->body());
                return ['success' => false, 'mensaje' => 'No se pudo conectar con SUNAT/RENIEC en este momento.'];
            }

            $data = $response->json();

            if ($tipo === 'DNI') {
                $nombre = trim(($data['nombres'] ?? '') . ' ' . ($data['apellidoPaterno'] ?? '') . ' ' . ($data['apellidoMaterno'] ?? ''));
            } else {
                $nombre = trim($data['razonSocial'] ?? $data['nombre_o_razon_social'] ?? '');
            }

            if (empty($nombre)) {
                \Log::warning("ApisPeru sin nombre para {$tipo} {$doc}: " . json_encode($data));
                return ['success' => false, 'mensaje' => 'Documento no encontrado en padrón.'];
            }

            return [
                'success'         => true,
                'tipo'            => $tipo,
                'documento'       => $doc,
                'nombre_completo' => $nombre,
                'estado'          => $data['estado'] ?? 'ACTIVO',
                'condicion'       => $data['condicion'] ?? 'HABIDO',
                'direccion'       => $data['direccion'] ?? '',
            ];
        } catch (\Throwable $e) {
            \Log::error("ApisPeru Exception para {$tipo} {$doc}: " . $e->getMessage());
            return ['success' => false, 'mensaje' => 'Tiempo de espera agotado al consultar documento.'];
        }
    }

    private function generateQuotePdf(array $items, string $clientName, string $clientDoc, string $clientPhone): ?array
    {
        $quoteItems = [];
        $total = 0;

        foreach ($items as $item) {
            $product = DB::table('products')->where('id', $item['product_id'] ?? 0)->first();
            if ($product) {
                $qty = max(1, (int) ($item['quantity'] ?? 1));
                $unitPrice = (float) $product->sale_price;
                $lineTotal = $unitPrice * $qty;
                $total += $lineTotal;

                $quoteItems[] = [
                    'code'       => $product->code,
                    'name'       => $product->name,
                    'unit'       => $this->formatSunatUnit($product->unit),
                    'quantity'   => $qty,
                    'unit_price' => $unitPrice,
                    'subtotal'   => $lineTotal,
                ];
            }
        }

        if (empty($quoteItems)) {
            return null;
        }

        $subtotal = $total / 1.18;
        $igv = $total - $subtotal;
        $quoteNumber = 'COT-' . date('Ymd') . '-' . rand(100, 999);
        $cleanDoc = preg_replace('/\D/', '', $clientDoc);
        $docType = strlen($cleanDoc) === 11 ? 'RUC' : (strlen($cleanDoc) === 8 ? 'DNI' : 'DOC');

        $pdf = Pdf::loadView('pdf.cotizacion_bot', [
            'quoteNumber' => $quoteNumber,
            'date'        => now()->format('d/m/Y H:i'),
            'client'      => [
                'name'            => $clientName,
                'document_type'   => $docType,
                'document_number' => $clientDoc,
                'phone'           => $clientPhone,
            ],
            'items'       => $quoteItems,
            'subtotal'    => $subtotal,
            'igv'         => $igv,
            'total'       => $total,
        ]);

        // Guardar directamente en public/quotes para evitar restricciones de symlink en Hostinger
        $directory = public_path('quotes');
        if (!file_exists($directory)) {
            mkdir($directory, 0755, true);
        }

        $fileName = "{$quoteNumber}.pdf";
        file_put_contents("{$directory}/{$fileName}", $pdf->output());
        $pdfUrl = asset("quotes/{$fileName}");

        $docLabel = $clientDoc ? " ({$docType}: {$clientDoc})" : '';
        $waMessage = "Hola ELECTROREDES, deseo cerrar mi cotización *{$quoteNumber}* a nombre de *{$clientName}*{$docLabel} por un total de *S/ " . number_format($total, 2) . "*.\n\nDescargar PDF aquí: {$pdfUrl}";

        return [
            'quote_number' => $quoteNumber,
            'total'        => number_format($total, 2),
            'pdf_url'      => $pdfUrl,
            'whatsapp_url' => $this->buildWhatsappUrl($waMessage),
        ];
    }

    private function formatSunatUnit(?string $unit): string
    {
        return match (strtoupper((string) $unit)) {
            'NIU'   => 'unidad',
            'ZZ'    => 'servicio',
            'MTR'   => 'metro',
            'BX'    => 'caja',
            'PK'    => 'paquete',
            'KGM'   => 'kilogramo',
            'LTR'   => 'litro',
            'DZN'   => 'docena',
            'GLL'   => 'galón',
            'SET'   => 'juego',
            default => $unit ?: 'unidad',
        };
    }

    private function buildWhatsappUrl(string $text): string
    {
        return "https://wa.me/{$this->whatsappNumber}?text=" . urlencode($text);
    }

    private function fallbackResponse(string $userMessage)
    {
        $directProducts = $this->searchProductsInDatabase($userMessage);

        if ($directProducts->isNotEmpty()) {
            return response()->json([
                'reply'         => 'Encontré estas opciones disponibles en nuestro catálogo de ELECTROREDES. Si necesitas una cotización formal o asesoría técnica, puedes escribirnos directo por WhatsApp:',
                'needs_human'   => false,
                'whatsapp_url'  => $this->buildWhatsappUrl("Hola ELECTROREDES, consulto por: {$userMessage}"),
                'quote_pdf_url' => null,
                'cart_action'   => null,
                'products'      => $directProducts->values()
            ], 200);
        }

        return response()->json([
            'reply'         => 'En este momento nuestro asistente IA tiene alta demanda. Puedes comunicarte directamente con un asesor comercial en Moquegua por WhatsApp:',
            'needs_human'   => true,
            'whatsapp_url'  => $this->buildWhatsappUrl("Hola ELECTROREDES, necesito ayuda con: {$userMessage}"),
            'quote_pdf_url' => null,
            'cart_action'   => null,
            'products'      => []
        ], 200);
    }
}