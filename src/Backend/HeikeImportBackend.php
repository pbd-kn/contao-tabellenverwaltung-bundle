<?php
declare(strict_types=1);
namespace PBDKN\TabellenverwaltungBundle\Backend;
use Contao\BackendModule;
use Contao\BackendUser;
use Contao\Input;
use Contao\System;
use Contao\CoreBundle\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfToken;
final class HeikeImportBackend extends BackendModule
{
    protected $strTemplate = 'be_directory_heike_import';
    protected function compile(): void
    {
        if (!BackendUser::getInstance()->isAdmin) { throw new AccessDeniedException('Die Übernahme ist nur für Administratoren verfügbar.'); }
        $container = System::getContainer();
        $request = $container->get('request_stack')->getCurrentRequest();
        $session = $request->getSession();
        $csrf = $container->get('contao.csrf.token_manager');
        $import = new HeikePriceImport($container->get('database_connection'));
        $title = Input::post('title');
        $title = is_string($title) ? trim($title) : 'Heike Preisliste';
        $preview = null;
        $message = $error = '';
        if ($request->isMethod('POST') && Input::post('FORM_SUBMIT') === 'directory_heike_import') {
            $token = Input::post('REQUEST_TOKEN');
            if (!is_string($token) || !$csrf->isTokenValid(new CsrfToken($container->getParameter('contao.csrf_token_name'), $token))) { throw new AccessDeniedException('Ungültiges Anfragetoken.'); }
            try {
                if (Input::post('action') === 'execute') {
                    $previous = $session->get('directory_heike_preview');
                    if (!is_array($previous) || ($previous['title'] ?? null) !== $title || Input::post('confirmed') !== '1') { throw new \RuntimeException('Bitte zuerst die Vorschau prüfen und die Übernahme bestätigen.'); }
                    $id = $import->execute($title, $previous['fingerprint']);
                    $session->remove('directory_heike_preview');
                    $message = 'Übernahme abgeschlossen: Tabelle ID '.$id.'. Alle Einträge sind unveröffentlicht. Die ursprüngliche Preisliste und die bisherige Website-Ausgabe bleiben unverändert.';
                } else {
                    $preview = $import->preview($title);
                    $session->set('directory_heike_preview', ['title' => $title, 'fingerprint' => $preview['fingerprint']]);
                }
            } catch (\Throwable $exception) { $error = $exception->getMessage(); $session->remove('directory_heike_preview'); }
        }
        $this->Template->targetTitle = $title;
        $this->Template->preview = $preview;
        $this->Template->message = $message;
        $this->Template->error = $error;
        $this->Template->token = $csrf->getDefaultTokenValue();
    }
}
