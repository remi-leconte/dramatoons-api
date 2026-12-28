<?php

// Processus lancé par SuiviErreursTest : une requête épuise la mémoire de PHP, qui s'arrête comme en production, puis
// les événements reçus par le suivi des erreurs sont affichés.

use App\Kernel;
use App\Tests\SuiviErreursSimule;
use Sentry\Event;
use Symfony\Component\ErrorHandler\ErrorHandler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;

$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'test';
require __DIR__.'/bootstrap.php';

ErrorHandler::register();
$noyau = new Kernel('test', false);
$noyau->boot();
$noyau->getContainer()->get('event_dispatcher')->addListener('kernel.request', static function (RequestEvent $event): void {
    // La page d'erreur de Symfony est une sous-requête
    if (!$event->isMainRequest()) {
        return;
    }
    // La bibliothèque peut n'inscrire sa fonction d'arrêt que pendant l'arrêt : celle qui affiche s'inscrit alors après elle
    register_shutdown_function(static fn () => register_shutdown_function(static function (): void {
        ob_get_level() > 0 && ob_end_clean();
        echo "\n", json_encode(array_map(static fn (Event $evenement): string => $evenement->getContexts()['erreur']['message'], SuiviErreursSimule::evenements()));
    }));
    ini_set('memory_limit', (string) (memory_get_usage(true) + 32 * 1024 * 1024));
    str_repeat('a', 64 * 1024 * 1024);
}, 1000);
$noyau->handle(Request::create('/login'));
