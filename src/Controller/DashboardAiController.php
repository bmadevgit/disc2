<?php

declare(strict_types=1);

namespace App\Controller;

use App\Application\Query\DashboardAssistant;
use App\Security\User;
use Symfony\Component\HttpFoundation\{JsonResponse, Request};
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[AsController]
final class DashboardAiController
{
    public function __invoke(Request $request, #[CurrentUser] User $user, DashboardAssistant $assistant): JsonResponse
    {
        $filters = [];
        foreach (['unit', 'month', 'year'] as $key) {
            $value = $request->request->get($key);
            if (!is_string($value) || trim($value) === '') {
                $value = $request->query->get($key);
            }
            if (is_string($value) && trim($value) !== '') {
                $filters[$key] = trim($value);
            }
        }
        $result = $assistant->summarize($user->scope, $filters);
        return new JsonResponse($result, $result['ok'] ? 200 : 503);
    }
}
