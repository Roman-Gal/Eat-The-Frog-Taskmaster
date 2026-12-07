<?php
namespace App\Controller;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;
final class PageController
{
    public function __construct(private Environment $twig, private string $environment, private string $appUrl, private string $botUsername, private \App\FrogAssets $frogs) {}
    #[Route('/', methods: ['GET'])]
    public function index(): Response { return new Response($this->twig->render('app.html.twig', ['development' => $this->environment === 'dev', 'appUrl' => $this->appUrl, 'botUrl' => 'https://t.me/'.$this->botUsername])); }
    #[Route('/healthz', methods: ['GET'])]
    public function health(): Response { return new Response('ok', 200, ['Content-Type' => 'text/plain']); }
    #[Route('/frogs', methods: ['GET'])]
    public function frogs(): Response { return new Response($this->twig->render('frogs.html.twig', ['frogs' => $this->frogs->all()])); }
}
