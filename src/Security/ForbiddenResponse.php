<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Authorization\AccessDeniedHandlerInterface;

final class ForbiddenResponse implements AccessDeniedHandlerInterface
{
    public function handle(Request $request, AccessDeniedException $accessDeniedException): Response
    {
        $route = $request->attributes->get('_route');
        if ($route === 'dashboard_ai') {
            return new JsonResponse(['ok'=>false, 'message'=>'ไม่มีสิทธิ์ใช้งานผู้ช่วย AI'], Response::HTTP_FORBIDDEN);
        }
        $message = match ($route) {
            'case_detail', 'case_detail_clean', 'csc_penalty_order_modal' => 'ไม่มีสิทธิ์เข้าดูสำนวนนี้',
            'subject_detail', 'subject_detail_clean' => 'ไม่มีสิทธิ์เข้าดูสำนวน',
            'case_save', 'case_delete', 'investigation_delete', 'inquiry_delete', 'csc_tracking_save', 'discipline_save' => 'ไม่มีสิทธิ์แก้ไข',
            'comment2_save' => 'ไม่มีสิทธิ์แก้ไขสำนวน',
            default => 'ไม่มีสิทธิ์',
        };
        if (in_array($route, ['case_save', 'case_delete', 'investigation_delete', 'inquiry_delete', 'csc_tracking_save'], true)
            && ($request->isXmlHttpRequest() || str_contains((string)$request->headers->get('Accept', ''), 'application/json'))) {
            return new JsonResponse(['ok' => false, 'message' => $message], Response::HTTP_FORBIDDEN);
        }
        return new Response($message, Response::HTTP_FORBIDDEN);
    }
}
