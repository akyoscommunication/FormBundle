<?php

namespace Akyos\FormBundle\Service;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Bundle\SecurityBundle\Security;

class ExtendSidebar
{
    private readonly UrlGeneratorInterface $router;

    private readonly Security $security;

    public function __construct(UrlGeneratorInterface $router, Security $security)
    {
        $this->router = $router;
        $this->security = $security;
    }

    public function getTemplate($route): Response
    {
        $template = '';
        if ($this->security->isGranted('formulaire-de-contact')) {
            $template = '<li class="' . (str_contains((string) $route, "contact_form") && !str_contains((string) $route, "contact_form_submission") ? "active" : "") . '"><a href="' . $this->router->generate('contact_form_index') . '">Formulaire de contact</a></li>';
        }
        if ($this->security->isGranted('formulaire-envoyés')) {
            $template .= '<li class="' . (str_contains((string) $route, "contact_form_submission") ? "active" : "") . '"><a href="' . $this->router->generate('contact_form_submission_index') . '">Formulaires envoyés</a></li>';
        }
        return new Response($template);
    }
}