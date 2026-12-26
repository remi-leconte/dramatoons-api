<?php

namespace App\OpenApi;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\PathItem;
use ApiPlatform\OpenApi\Model\RequestBody;
use ApiPlatform\OpenApi\Model\Response;
use ApiPlatform\OpenApi\OpenApi;
use ArrayObject;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;

// Priorité fixée à -10 pour passer après le bundle Lexik et pouvoir modifier sa documentation
#[AsDecorator(decorates: 'api_platform.openapi.factory', priority: -10)]
final class OpenApiFactory implements OpenApiFactoryInterface
{
    private const CONNEXION_REFUSEE = 'Identifiants invalides : {code, message} ; compte désactivé : {code, message, type}, type `compte-desactive`';
    private const TROP_DE_TENTATIVES = 'Trop de tentatives de connexion (login_throttling) : {code, message}, en-tête Retry-After';

    public function __construct(
        private OpenApiFactoryInterface $inner
    ) {}

    public function __invoke(array $context = []): OpenApi
    {
        $openApi = $this->inner->__invoke($context);

        // Permet de se connecter via swagger (via le bouton "Authorize")
        $openApi = $openApi->withSecurity([['JWT' => []]]);

        $paths = $openApi->getPaths();

        // Modification de la route /login créé par Lexik
        $loginPath = '/login'; 
        $loginPathItem = $paths->getPath($loginPath);
        
        if ($loginPathItem !== null) {
            $loginPost = $loginPathItem->getPost();

            if ($loginPost !== null) {
                $newLoginPost = $loginPost->withTags(['Security']) // Modification du tag
                    ->withResponse('401', new Response(self::CONNEXION_REFUSEE))
                    ->withResponse('429', new Response(self::TROP_DE_TENTATIVES));
                $paths->addPath($loginPath, $loginPathItem->withPost($newLoginPost));
            }
        }

        // Modification de la documentation pour la route /token/refresh
        $refreshPathItem = new PathItem(
            post: new Operation(
                operationId: 'postRefreshToken',
                tags: ['Security'],
                summary: 'Rafraîchir le token JWT',
                requestBody: new RequestBody(
                    description: 'Le refresh token généré lors du login',
                    content: new ArrayObject([
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'refresh_token' => [
                                        'type' => 'string',
                                        'example' => 'votre_refresh_token_ici'
                                    ]
                                ],
                                'required' => ['refresh_token']
                            ]
                        ]
                    ]),
                    required: true
                ),
                responses: [
                    '200' => new Response('Token rafraîchi avec succès'),
                ],
            ),
        );
        $paths->addPath('/token/refresh', $refreshPathItem);

        // Déconnexion de l'extension (logout du pare-feu jwt), qu'API Platform ne documente pas
        $paths->addPath('/token/invalidate', new PathItem(
            post: new Operation(
                operationId: 'postInvalidateToken',
                tags: ['Security'],
                summary: 'Déconnecter l’extension : révoquer son refresh token (les JWT déjà émis restent valables jusqu’à leur fin)',
                requestBody: new RequestBody(
                    content: new ArrayObject([
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => ['refresh_token' => ['type' => 'string']],
                                'required' => ['refresh_token'],
                            ],
                        ],
                    ]),
                    required: true
                ),
                responses: [
                    '200' => new Response('Refresh token révoqué, ou déjà invalide : {code, message}'),
                    '400' => new Response('refresh_token absent : {code, message}'),
                    '401' => new Response('JWT envoyé en en-tête expiré ou refusé, rien n’est révoqué : {code, message}'),
                ],
                security: [],
            ),
        ));

        // Connexion du site (pare-feu session_login) et sa déconnexion (main), qu'API Platform ne documente pas
        $paths->addPath('/session/login', new PathItem(
            post: new Operation(
                operationId: 'postSessionLogin',
                tags: ['Security'],
                summary: 'Connecter le site (cookies de session et « se souvenir de moi », httpOnly)',
                requestBody: new RequestBody(
                    content: new ArrayObject([
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'login' => ['type' => 'string'],
                                    'password' => ['type' => 'string'],
                                ],
                                'required' => ['login', 'password'],
                            ],
                        ],
                    ]),
                    required: true
                ),
                responses: [
                    '200' => new Response('Connecté : user {id, login, roles, verified}, sans jeton'),
                    '401' => new Response(self::CONNEXION_REFUSEE),
                    '429' => new Response(self::TROP_DE_TENTATIVES),
                ],
                security: [],
            ),
        ));
        $paths->addPath('/session/logout', new PathItem(
            post: new Operation(
                operationId: 'postSessionLogout',
                tags: ['Security'],
                summary: 'Déconnecter le site, par son cookie de session (pas par un jeton) : session détruite, cookies effacés',
                responses: [
                    '204' => new Response('Déconnecté'),
                ],
                security: [],
            ),
        ));

        return $openApi;
    }
}