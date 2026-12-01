<?php
namespace App;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
final class HttpPolicy
{
    #[AsEventListener(event: 'kernel.exception')]
    public function exception(ExceptionEvent $event): void
    {
        if (!str_starts_with($event->getRequest()->getPathInfo(), '/api/')) { return; }
        $error = $event->getThrowable();
        $status = $error instanceof Problem ? $error->status : ($error instanceof HttpExceptionInterface ? $error->getStatusCode() : 500);
        $event->setResponse(new JsonResponse([
            'error' => $status >= 500 ? 'Сервер не зміг завершити дію. Спробуйте ще раз.' : $error->getMessage(),
            ...($error instanceof Problem ? $error->details : []),
        ], $status));
    }
    #[AsEventListener(event: 'kernel.response')]
    public function response(ResponseEvent $event): void
    {
        $response = $event->getResponse();
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $response->headers->set('Content-Security-Policy', "default-src 'self'; script-src 'self' https://telegram.org; style-src 'self'; img-src 'self' data:; connect-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'self' https://web.telegram.org https://*.telegram.org");
        if ($event->getRequest()->isSecure()) { $response->headers->set('Strict-Transport-Security', 'max-age=31536000'); }
    }
}
