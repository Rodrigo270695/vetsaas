<?php

declare(strict_types=1);

namespace App\Services\OpenWa;

use App\Support\OpenWa\OpenWaSessionStartGate;
use App\Support\OpenWa\OpenWaWebhookEvents;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Cliente HTTP para OpenWA ({@see https://www.open-wa.org/}).
 */
final class OpenWaClient
{
    public function isConfigured(): bool
    {
        return (bool) config('openwa.enabled')
            && trim((string) config('openwa.api_key', '')) !== '';
    }

    /**
     * OpenWA no contestó (timeout, 429, gateway). No es un desacople de la sesión.
     */
    public static function isTransientGatewayError(string $message): bool
    {
        return OpenWaRateLimitedException::matches($message)
            || str_contains($message, 'Error de red con OpenWA')
            || str_contains($message, 'Operation timed out')
            || str_contains($message, 'cURL error 28')
            || str_contains($message, 'HTTP 502')
            || str_contains($message, 'HTTP 503')
            || str_contains($message, 'HTTP 504');
    }

    /**
     * ¿El proceso OpenWA atiende HTTP? Timeout muy corto; si está congelado, false.
     */
    public function ping(): bool
    {
        try {
            $this->request('get', '/', null, max(2, (int) config('openwa.ping_timeout_seconds', 4)));

            return true;
        } catch (\Throwable $e) {
            $message = $e->getMessage();

            if (
                str_contains($message, 'Error de red')
                || str_contains($message, 'HTTP 502')
                || str_contains($message, 'HTTP 503')
                || str_contains($message, 'HTTP 504')
            ) {
                return false;
            }

            // 401/404 u otro HTTP: el proceso sí contestó.
            return true;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listSessions(): array
    {
        $ttl = max(0, (int) config('openwa.list_sessions_cache_seconds', 20));

        if ($ttl === 0) {
            return $this->fetchSessionList();
        }

        $cached = Cache::remember('openwa:sessions-list', $ttl, fn (): array => $this->fetchSessionList());

        return is_array($cached) ? $cached : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchSessionList(): array
    {
        $timeout = max(3, (int) config('openwa.lookup_timeout_seconds', 8));
        $response = $this->request('get', '/api/sessions', null, $timeout);

        return is_array($response) ? $response : [];
    }

    public function forgetSessionListCache(): void
    {
        Cache::forget('openwa:sessions-list');
    }

    /**
     * @return array<string, mixed>
     */
    public function findSessionByName(string $name): ?array
    {
        unset($name);

        // No listar GET /api/sessions: congela OpenWA con decenas de motores.
        return null;
    }

    /**
     * Una sola sesión por id. Timeout corto para no colgar PHP-FPM si OpenWA está trabado.
     *
     * @return array<string, mixed>|null
     */
    public function tryGetSession(string $sessionId): ?array
    {
        $sessionId = trim($sessionId);
        if ($sessionId === '') {
            return null;
        }

        try {
            $timeout = max(3, (int) config('openwa.lookup_timeout_seconds', 8));

            return $this->getSession($sessionId, $timeout);
        } catch (OpenWaRateLimitedException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            if (self::isTransientGatewayError($e->getMessage())) {
                throw $e;
            }

            return null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function createSession(string $name): array
    {
        $response = $this->request('post', '/api/sessions', [
            'name' => $name,
            'config' => ['autoReconnect' => true],
        ]);

        if (! is_array($response)) {
            throw new RuntimeException('OpenWA no devolvió sesión al crear.');
        }

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    public function getSession(string $sessionId, ?int $timeoutSeconds = null): array
    {
        $timeout = $timeoutSeconds ?? max(3, (int) config('openwa.lookup_timeout_seconds', 8));
        $response = $this->request('get', '/api/sessions/'.$sessionId, null, $timeout);

        if (! is_array($response)) {
            throw new RuntimeException('Sesión OpenWA no encontrada: '.$sessionId);
        }

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    public function getContact(string $sessionId, string $contactId): array
    {
        // OpenWA acepta número, 51999@c.us o 141...@lid (URL-encoded).
        $encoded = rawurlencode($contactId);

        $response = $this->request('get', '/api/sessions/'.$sessionId.'/contacts/'.$encoded);

        if (! is_array($response)) {
            throw new RuntimeException('OpenWA no devolvió datos del contacto.');
        }

        // Respuesta puede venir envuelta en { success, data: {...} }.
        if (isset($response['data']) && is_array($response['data'])) {
            return $response['data'];
        }

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    public function sendText(string $sessionId, string $chatId, string $text): array
    {
        $response = $this->request('post', '/api/sessions/'.$sessionId.'/messages/send-text', [
            'chatId' => $chatId,
            'text' => $text,
        ]);

        if (! is_array($response)) {
            throw new RuntimeException('OpenWA no confirmó el envío del mensaje.');
        }

        return $response;
    }

    /**
     * Mensajes persistidos en OpenWA (este motor no implementa getChatHistory).
     *
     * @return list<array<string, mixed>>
     */
    public function listChatMessagesLive(string $sessionId, string $chatId, int $limit = 20): array
    {
        return $this->listChatMessages($sessionId, $chatId, $limit);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listRecentMessages(string $sessionId, int $limit = 80): array
    {
        $limit = max(1, min(200, $limit));

        foreach ([
            '/api/sessions/'.$sessionId.'/messages?fromMe=false&limit='.$limit,
            '/api/sessions/'.$sessionId.'/messages?limit='.$limit,
        ] as $path) {
            try {
                $rows = $this->unwrapMessageList($this->request('get', $path));
            } catch (\Throwable) {
                continue;
            }
            if ($rows !== []) {
                return $rows;
            }
        }

        return [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listSessionChats(string $sessionId, int $limit = 50): array
    {
        $limit = max(1, min(100, $limit));

        return $this->unwrapMessageList($this->request(
            'get',
            '/api/sessions/'.$sessionId.'/chats?limit='.$limit,
        ));
    }

    /**
     * Historial persistido en la BD de OpenWA. No usa /history (501 en Baileys).
     *
     * @return list<array<string, mixed>>
     */
    public function listChatMessages(string $sessionId, string $chatId, int $limit = 20): array
    {
        $limit = max(1, min(50, $limit));
        $encoded = rawurlencode($chatId);

        return $this->unwrapMessageList($this->request(
            'get',
            '/api/sessions/'.$sessionId.'/messages?chatId='.$encoded.'&limit='.$limit,
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function unwrapMessageList(mixed $response): array
    {
        if (! is_array($response)) {
            return [];
        }

        $candidates = [$response];
        if (isset($response['data']) && is_array($response['data'])) {
            $candidates[] = $response['data'];
        }

        foreach ($candidates as $candidate) {
            foreach (['messages', 'items', 'rows'] as $listKey) {
                if (isset($candidate[$listKey]) && is_array($candidate[$listKey])) {
                    $candidate = $candidate[$listKey];
                    break;
                }
            }
            if ($candidate === [] || ! array_is_list($candidate)) {
                continue;
            }

            $out = [];
            foreach ($candidate as $row) {
                if (is_array($row)) {
                    $out[] = $row;
                }
            }

            return $out;
        }

        return [];
    }

    /**
     * Igual que {@see sendText}, pero si OpenWA responde 5xx tardío (el mensaje
     * suele haber salido), se asume entrega. Un timeout con 0 bytes NO se asume:
     * OpenWA no respondió y el mensaje probablemente no salió → el caller reintenta.
     *
     * @return array<string, mixed>
     */
    public function sendTextWithDeliveryFallback(string $sessionId, string $chatId, string $text): array
    {
        try {
            return $this->sendText($sessionId, $chatId, $text);
        } catch (\Throwable $error) {
            if ($this->isNoResponseTimeout($error)) {
                Log::warning('OpenWA send-text: timeout sin respuesta; no se asume envío', [
                    'error' => $error->getMessage(),
                    'chat_id' => $chatId,
                    'session_id' => $sessionId,
                ]);

                throw $error;
            }

            if ($this->isAmbiguousDeliveryError($error)) {
                Log::warning('OpenWA send-text: respuesta ambigua; se asume envío OK', [
                    'error' => $error->getMessage(),
                    'chat_id' => $chatId,
                ]);

                return ['messageId' => null, 'assumed_delivery' => true];
            }

            throw $error;
        }
    }

    /**
     * Timeout de red sin ningún byte: no hubo confirmación de entrega.
     */
    public function isNoResponseTimeout(\Throwable $error): bool
    {
        return $this->isNoResponseTimeoutMessage($error->getMessage());
    }

    public function isNoResponseTimeoutMessage(string $message): bool
    {
        if ($message === '') {
            return false;
        }

        if (str_contains($message, '0 bytes received')) {
            return true;
        }

        // cURL 28 sin cuerpo útil
        return str_contains($message, 'cURL error 28')
            && (str_contains($message, '0 bytes') || str_contains($message, 'Operation timed out'));
    }

    /**
     * OpenWA a veces responde timeout / 5xx aunque el mensaje ya llegó a WhatsApp.
     * No incluye timeouts sin respuesta ({@see isNoResponseTimeoutMessage}).
     */
    public function isAmbiguousDeliveryError(\Throwable $error): bool
    {
        return $this->isAmbiguousDeliveryErrorMessage($error->getMessage());
    }

    public function isAmbiguousDeliveryErrorMessage(string $message): bool
    {
        if ($message === '') {
            return false;
        }

        if ($this->isNoResponseTimeoutMessage($message)) {
            return false;
        }

        if (str_contains($message, 'Error de red con OpenWA')
            || str_contains($message, 'Internal server error')
            || str_contains($message, '"statusCode":500')) {
            return true;
        }

        return (bool) preg_match('/OpenWA HTTP 5\d{2}/', $message);
    }

    /**
     * @return array<string, mixed>
     */
    public function startSession(string $sessionId): array
    {
        $response = $this->request('post', '/api/sessions/'.$sessionId.'/start');

        if (! is_array($response)) {
            throw new RuntimeException('OpenWA no pudo iniciar la sesión.');
        }

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    public function getQrCode(string $sessionId): array
    {
        $response = $this->request('get', '/api/sessions/'.$sessionId.'/qr');

        if (! is_array($response)) {
            throw new RuntimeException('OpenWA no devolvió código QR.');
        }

        return $response;
    }

    /**
     * Si la sesión está caída, intenta {@see startSession} (sin stop)
     * para recuperar la auth persistida en OpenWA y evitar re-escanear QR.
     * Tras el start, espera unos segundos y reconsulta: OpenWA a menudo
     * pasa por initializing antes de volver a ready.
     *
     * @return array{attempted: bool, remote: ?array<string, mixed>, error: ?string}
     */
    public function tryStartIfDown(string $sessionId, string $status, bool $waitForStartSlot = false): array
    {
        // created = sesión nueva sin motor; sin start no hay QR (OpenWA Baileys).
        if (! in_array($status, ['created', 'disconnected', 'failed'], true)) {
            return ['attempted' => false, 'remote' => null, 'error' => null];
        }

        $gate = app(OpenWaSessionStartGate::class);

        $ran = $gate->run(function () use ($sessionId, $status): array {
            try {
                $this->startSession($sessionId);
                $remote = $this->waitForSessionProgress($sessionId, $status);

                Log::info('OpenWA reconnect attempted', [
                    'session_id' => $sessionId,
                    'from_status' => $status,
                    'to_status' => $remote['status'] ?? null,
                ]);

                return ['attempted' => true, 'remote' => $remote, 'error' => null];
            } catch (\Throwable $e) {
                if ($this->isAlreadyRunningError($e)) {
                    $remote = $this->tryGetSession($sessionId);

                    Log::info('OpenWA start skipped: engine already running', [
                        'session_id' => $sessionId,
                        'from_status' => $status,
                        'to_status' => $remote['status'] ?? null,
                        'error' => $e->getMessage(),
                    ]);

                    return ['attempted' => false, 'remote' => $remote, 'error' => null];
                }

                Log::warning('OpenWA reconnect failed', [
                    'session_id' => $sessionId,
                    'from_status' => $status,
                    'error' => $e->getMessage(),
                ]);

                return ['attempted' => true, 'remote' => null, 'error' => $e->getMessage()];
            }
        }, $waitForStartSlot);

        if (! is_array($ran)) {
            return [
                'attempted' => false,
                'remote' => $this->tryGetSession($sessionId),
                'error' => $waitForStartSlot
                    ? 'Otro WhatsApp está arrancando; espera 1–2 minutos e intenta de nuevo.'
                    : 'start_slot_busy',
            ];
        }

        return $ran;
    }

    /**
     * Reconsulta la sesión mientras OpenWA arranca tras un start.
     *
     * @return array<string, mixed>
     */
    private function waitForSessionProgress(string $sessionId, string $fromStatus): array
    {
        $remote = $this->getSession($sessionId);
        $status = (string) ($remote['status'] ?? $fromStatus);

        if (in_array($status, ['ready', 'qr_ready', 'authenticating', 'initializing'], true)) {
            return $remote;
        }

        $wait = min(2, max(0, (int) config('openwa.reconnect_poll_seconds', 3)));
        if ($wait > 0) {
            sleep($wait);
            $remote = $this->getSession($sessionId);
        }

        return $remote;
    }

    /**
     * Detiene la sesión y desconecta WhatsApp (API desplegada: POST /stop, sin /logout).
     *
     * @return array<string, mixed>
     */
    public function stopSession(string $sessionId): array
    {
        $response = $this->request('post', '/api/sessions/'.$sessionId.'/stop');

        if (! is_array($response)) {
            throw new RuntimeException('OpenWA no confirmó la desconexión de WhatsApp.');
        }

        return $response;
    }

    /**
     * Borra la sesión en OpenWA (deja de ocupar motor/QR).
     */
    public function deleteSession(string $sessionId): void
    {
        $this->request('delete', '/api/sessions/'.$sessionId);
        $this->forgetSessionListCache();
    }

    /**
     * Registra el webhook de mensajes entrantes para una sesión.
     *
     * @see https://github.com/rmyndharis/OpenWA/blob/main/docs/06-api-specification.md
     *
     * @return array<string, mixed>
     */
    public function registerWebhook(string $sessionId, string $url, ?string $secret = null): array
    {
        $payload = [
            'url' => $url,
            'events' => OpenWaWebhookEvents::inboundMessageSubscriptions(),
        ];

        if ($secret !== null && $secret !== '') {
            $payload['secret'] = $secret;
            $payload['headers'] = [
                'X-Webhook-Secret' => $secret,
            ];
        }

        $response = $this->request('post', '/api/sessions/'.$sessionId.'/webhooks', $payload);

        if (! is_array($response)) {
            throw new RuntimeException('OpenWA no confirmó el registro del webhook.');
        }

        return $response;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listAllWebhooks(int $limit = 1000): array
    {
        $response = $this->request('get', '/api/webhooks?limit='.$limit);

        if (! is_array($response)) {
            return [];
        }

        if (isset($response['data']) && is_array($response['data'])) {
            return $response['data'];
        }

        return $response;
    }

    /**
     * Actualiza un webhook (parcial). Útil para alinear secret/headers.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function updateWebhook(string $sessionId, string $webhookId, array $payload): array
    {
        $path = '/api/sessions/'.$sessionId.'/webhooks/'.$webhookId;

        try {
            $response = $this->request('put', $path, $payload);
        } catch (RuntimeException $e) {
            if (! str_contains($e->getMessage(), 'HTTP 405')) {
                throw $e;
            }
            $response = $this->request('patch', $path, $payload);
        }

        if (! is_array($response)) {
            throw new RuntimeException('OpenWA no confirmó la actualización del webhook.');
        }

        return $response;
    }

    public function deleteWebhook(string $sessionId, string $webhookId): void
    {
        $this->request('delete', '/api/sessions/'.$sessionId.'/webhooks/'.$webhookId);
    }

    /**
     * Dispara un POST de prueba al URL del webhook (útil para validar auth).
     *
     * @return array{success?: bool, statusCode?: int, error?: string}
     */
    public function testWebhook(string $sessionId, string $webhookId): array
    {
        $response = $this->request('post', '/api/sessions/'.$sessionId.'/webhooks/'.$webhookId.'/test');

        return is_array($response) ? $response : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listWebhooks(string $sessionId): array
    {
        $response = $this->request('get', '/api/sessions/'.$sessionId.'/webhooks');

        if (! is_array($response)) {
            return [];
        }

        if (isset($response['data']) && is_array($response['data'])) {
            return $response['data'];
        }

        return $response;
    }

    /**
     * Envía una nota de voz (audio ogg/opus) a un chat de WhatsApp.
     *
     * El audio se guarda temporalmente en storage/app/public/salesbot/ y se
     * envía a OpenWA como URL pública. OpenWA descarga el archivo y lo envía
     * como PTT (nota de voz) al destinatario.
     *
     * El archivo temporal se borra automáticamente después del envío.
     *
     * @param  string  $sessionId  ID de la sesión OpenWA activa.
     * @param  string  $chatId  Chat destino (ej: "51987654321@c.us").
     * @param  string  $audioContent  Contenido binario del audio (ogg/opus).
     * @return array<string, mixed>
     */
    public function sendVoice(string $sessionId, string $chatId, string $audioContent): array
    {
        // Guardar temporalmente en storage público para que OpenWA lo descargue.
        $filename = 'voice_'.uniqid().'.ogg';
        $storagePath = 'salesbot/'.$filename;

        Storage::disk('public')->put($storagePath, $audioContent);

        try {
            // URL accesible por OpenWA (mismo servidor).
            $publicUrl = Storage::disk('public')->url($storagePath);

            // Si la URL es relativa, convertirla en absoluta con la URL de la app.
            if (! str_starts_with($publicUrl, 'http')) {
                $publicUrl = rtrim((string) config('app.url'), '/').$publicUrl;
            }

            $response = $this->request('post', '/api/sessions/'.$sessionId.'/messages/send-audio', [
                'chatId' => $chatId,
                'url' => $publicUrl,
            ]);
        } finally {
            // Borrar el archivo temporal siempre, haya éxito o error.
            Storage::disk('public')->delete($storagePath);
        }

        return is_array($response) ? $response : [];
    }

    /**
     * Envía un documento (PDF, etc.) por URL pública o contenido binario.
     *
     * - URL remota: OpenWA la descarga directamente.
     * - Binario: se guarda en storage público temporal (mismo patrón que {@see sendVoice}),
     *   OpenWA lo descarga por URL y se borra al terminar. No se usa base64 (límite 413 en OpenWA).
     *
     * @param  string|null  $url  URL http(s) remota.
     * @param  string|null  $binaryContent  Bytes del archivo.
     * @return array<string, mixed>
     */
    public function sendDocument(
        string $sessionId,
        string $chatId,
        ?string $url = null,
        ?string $binaryContent = null,
        string $filename = 'documento.pdf',
        string $mimetype = 'application/pdf',
        ?string $caption = null,
    ): array {
        $captionTrimmed = $caption !== null && $caption !== ''
            ? mb_substr($caption, 0, 1024)
            : null;
        $safeFilename = mb_substr($filename !== '' ? $filename : 'documento.pdf', 0, 255);
        $mime = $mimetype !== '' ? $mimetype : 'application/pdf';

        $urlTrimmed = $url !== null ? trim($url) : '';
        if ($urlTrimmed !== '' && ($binaryContent === null || $binaryContent === '')) {
            return $this->postDocumentWithDeliveryFallback($sessionId, [
                'chatId' => $chatId,
                'url' => $urlTrimmed,
                'filename' => $safeFilename,
                'mimetype' => $mime,
                'caption' => $captionTrimmed,
            ]);
        }

        if ($binaryContent === null || $binaryContent === '') {
            throw new RuntimeException('sendDocument requiere url o contenido binario.');
        }

        $ext = pathinfo($safeFilename, PATHINFO_EXTENSION) ?: 'pdf';
        $storagePath = 'whatsapp-temp/doc_'.uniqid('', true).'.'.$ext;
        Storage::disk('public')->put($storagePath, $binaryContent);

        $publicUrl = Storage::disk('public')->url($storagePath);
        if (! str_starts_with($publicUrl, 'http')) {
            $publicUrl = rtrim((string) config('app.url'), '/').$publicUrl;
        }

        try {
            $result = $this->postDocumentWithDeliveryFallback($sessionId, [
                'chatId' => $chatId,
                'url' => $publicUrl,
                'filename' => $safeFilename,
                'mimetype' => $mime,
                'caption' => $captionTrimmed,
            ]);
        } catch (RuntimeException $urlError) {
            Storage::disk('public')->delete($storagePath);

            throw $urlError;
        }

        if (! ($result['_assumed_delivery'] ?? false)) {
            Storage::disk('public')->delete($storagePath);
        }

        unset($result['_assumed_delivery']);

        return $result;
    }

    /**
     * Envía una imagen por URL pública (OpenWA la descarga). Preferir disco `public`
     * permanente; no usa base64 (límite 413).
     *
     * @return array<string, mixed>
     */
    public function sendImage(
        string $sessionId,
        string $chatId,
        string $url,
        ?string $caption = null,
    ): array {
        $urlTrimmed = trim($url);
        if ($urlTrimmed === '' || ! str_starts_with($urlTrimmed, 'http')) {
            throw new RuntimeException('sendImage requiere una URL http(s) pública.');
        }

        $captionTrimmed = $caption !== null && $caption !== ''
            ? mb_substr($caption, 0, 1024)
            : null;

        $payload = [
            'chatId' => $chatId,
            'url' => $urlTrimmed,
        ];
        if ($captionTrimmed !== null) {
            $payload['caption'] = $captionTrimmed;
        }

        try {
            return $this->postImage($sessionId, $payload);
        } catch (RuntimeException $error) {
            if ($this->shouldAssumeDelivered($error)) {
                Log::warning('OpenWA send-image: respuesta ambigua; se asume envío OK', [
                    'error' => $error->getMessage(),
                    'source_url' => $urlTrimmed,
                ]);

                return ['messageId' => null, 'assumed_delivery' => true];
            }

            throw $error;
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function postImage(string $sessionId, array $payload): array
    {
        $apiKey = trim((string) config('openwa.api_key', ''));
        if ($apiKey === '') {
            throw new RuntimeException('OPENWA_API_KEY no configurada.');
        }

        $url = rtrim((string) config('openwa.api_url'), '/')
            .'/api/sessions/'.$sessionId.'/messages/send-image';

        try {
            $response = Http::timeout((int) config('openwa.document_timeout_seconds', 90))
                ->acceptJson()
                ->withHeaders(['X-API-Key' => $apiKey])
                ->post($url, $payload);
        } catch (RequestException $e) {
            throw new RuntimeException('Error de red con OpenWA: '.$e->getMessage(), 0, $e);
        }

        if (! $response->successful()) {
            $this->throwHttpError($response->status(), (string) $response->body());
        }

        $json = $response->json();
        if (! is_array($json)) {
            return ['messageId' => null];
        }

        return $json;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function postDocumentWithDeliveryFallback(string $sessionId, array $payload): array
    {
        try {
            return $this->postDocument($sessionId, $payload);
        } catch (RuntimeException $error) {
            if ($this->shouldAssumeDelivered($error)) {
                Log::warning('OpenWA send-document: respuesta ambigua; se asume envío OK', [
                    'error' => $error->getMessage(),
                    'filename' => $payload['filename'] ?? null,
                    'source_url' => $payload['url'] ?? null,
                ]);

                return ['messageId' => null, '_assumed_delivery' => true];
            }

            throw $error;
        }
    }

    private function shouldAssumeDelivered(RuntimeException $error): bool
    {
        return $this->isAmbiguousDeliveryError($error);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function postDocument(string $sessionId, array $payload): array
    {
        if (($payload['caption'] ?? null) === null) {
            unset($payload['caption']);
        }

        $apiKey = trim((string) config('openwa.api_key', ''));
        if ($apiKey === '') {
            throw new RuntimeException('OPENWA_API_KEY no configurada.');
        }

        $url = rtrim((string) config('openwa.api_url'), '/')
            .'/api/sessions/'.$sessionId.'/messages/send-document';

        try {
            $response = Http::timeout((int) config('openwa.document_timeout_seconds', 90))
                ->acceptJson()
                ->withHeaders(['X-API-Key' => $apiKey])
                ->post($url, $payload);
        } catch (RequestException $e) {
            throw new RuntimeException('Error de red con OpenWA: '.$e->getMessage(), 0, $e);
        }

        if (! $response->successful()) {
            $this->throwHttpError($response->status(), (string) $response->body());
        }

        $json = $response->json();
        if (! is_array($json)) {
            return ['messageId' => null];
        }

        if (isset($json['data']) && is_array($json['data'])) {
            return $json['data'];
        }

        return $json;
    }

    /**
     * Descarga el contenido binario de un mensaje de media (audio, imagen, doc).
     *
     * OpenWA incluye en el payload del webhook el campo `mediaUrl` o `body`
     * con la URL del archivo. Este método lo descarga y devuelve el contenido.
     *
     * @return string Contenido binario del archivo.
     */
    public function downloadMedia(string $mediaUrl): string
    {
        $apiKey = trim((string) config('openwa.api_key', ''));

        // Si la URL es relativa al servidor OpenWA, le anteponemos la base.
        if (! str_starts_with($mediaUrl, 'http')) {
            $base = rtrim((string) config('openwa.api_url'), '/');
            $mediaUrl = $base.'/'.ltrim($mediaUrl, '/');
        }

        try {
            $response = Http::timeout(30)
                ->withHeaders($apiKey !== '' ? ['X-API-Key' => $apiKey] : [])
                ->get($mediaUrl);
        } catch (\Throwable $e) {
            throw new RuntimeException('Error al descargar media de OpenWA: '.$e->getMessage(), 0, $e);
        }

        if (! $response->successful()) {
            throw new RuntimeException('OpenWA devolvió HTTP '.$response->status().' al descargar el audio.');
        }

        return (string) $response->body();
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @return array<string, mixed>|list<array<string, mixed>>|null
     */
    private function request(string $method, string $path, ?array $body = null, ?int $timeoutSeconds = null): mixed
    {
        $apiKey = trim((string) config('openwa.api_key', ''));
        if ($apiKey === '') {
            throw new RuntimeException('OPENWA_API_KEY no configurada.');
        }

        $url = rtrim((string) config('openwa.api_url'), '/').$path;

        try {
            $pending = Http::timeout((int) ($timeoutSeconds ?? config('openwa.timeout_seconds', 30)))
                ->acceptJson()
                ->withHeaders(['X-API-Key' => $apiKey]);

            $response = match ($method) {
                'get' => $pending->get($url),
                'post' => $pending->post($url, $body ?? []),
                'put' => $pending->put($url, $body ?? []),
                'patch' => $pending->patch($url, $body ?? []),
                'delete' => $pending->delete($url),
                default => throw new RuntimeException('Método HTTP no soportado: '.$method),
            };
        } catch (ConnectionException|RequestException $e) {
            throw new RuntimeException('Error de red con OpenWA: '.$e->getMessage(), 0, $e);
        }

        if (! $response->successful()) {
            $this->throwHttpError($response->status(), (string) $response->body());
        }

        $json = $response->json();

        return is_array($json) ? $json : [];
    }

    public function isRateLimited(): bool
    {
        return Cache::has('openwa:rate-limited');
    }

    public function clearRateLimited(): void
    {
        Cache::forget('openwa:rate-limited');
        Cache::forget('openwa:rate-limited-until');
    }

    public function rateLimitRetryAfterSeconds(): int
    {
        $default = max(60, (int) config('openwa.rate_limit_cooldown_seconds', 240));
        if (! $this->isRateLimited()) {
            return $default;
        }

        $until = Cache::get('openwa:rate-limited-until');
        if (is_numeric($until)) {
            return max(1, (int) $until - time());
        }

        return $default;
    }

    public function markRateLimited(): void
    {
        $seconds = max(60, (int) config('openwa.rate_limit_cooldown_seconds', 240));
        // No renovar el plazo: si cada 429 lo reinicia, el QR nunca vuelve a salir.
        Cache::add('openwa:rate-limited', true, $seconds);
        Cache::add('openwa:rate-limited-until', time() + $seconds, $seconds);
        $this->forgetSessionListCache();
    }

    private function throwHttpError(int $status, string $body): never
    {
        if ($status === 429) {
            $this->markRateLimited();

            throw new OpenWaRateLimitedException('OpenWA HTTP 429: '.$body);
        }

        throw new RuntimeException('OpenWA HTTP '.$status.': '.$body);
    }

    private function isAlreadyRunningError(\Throwable $e): bool
    {
        $message = strtolower($e->getMessage());

        return str_contains($message, 'http 405')
            || str_contains($message, 'http 409')
            || str_contains($message, 'already started')
            || str_contains($message, 'already running')
            || str_contains($message, 'not allowed');
    }
}
