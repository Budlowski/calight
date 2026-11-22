<?php

declare(strict_types=1);

namespace App\Http;

use App\Application\NumberRangeService;
use App\View\View;
use JsonException;

final readonly class NumberRangeController
{
    public function __construct(private View $view, private NumberRangeService $service)
    {
    }

    public function register(Router $router): void
    {
        $router->add('GET', '/settings/number-ranges', fn (): Response => $this->view->render('settings/number-ranges'));
        $router->add('GET', '/api/number-ranges', function (Request $request): Response {
            $actor = Session::user() ?? [];
            $code = trim((string) ($request->query['preview'] ?? ''));
            return $code === ''
                ? Response::json(['data' => $this->service->overview($actor)])
                : Response::json(['data' => $this->service->preview($code, $request->query, $actor)]);
        });
        $router->add('PUT', '/api/number-ranges/{code}', function (Request $request, array $parameters): Response {
            if (!Session::verifyCsrf($request->headers['x-csrf-token'] ?? null)) throw new CsrfException('Sicherheitsprüfung fehlgeschlagen.');
            try { $data = json_decode($request->body, true, flags: JSON_THROW_ON_ERROR); }
            catch (JsonException) { return Response::json(['error' => 'Ungültiges JSON.'], 400); }
            if (!is_array($data)) return Response::json(['error' => 'Einstellungen müssen ein Objekt sein.'], 400);
            return Response::json(['data' => $this->service->update((string) $parameters['code'], $data, Session::user() ?? [])]);
        });
    }
}
