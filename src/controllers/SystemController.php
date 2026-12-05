<?php
declare(strict_types=1);

/** Systemseite (nur Admin): Prüfungen von Server, Datenbank, Zeit, Proxy, E-Mail und Sicherheit. */
final class SystemController extends Controller
{
    public function index(): void
    {
        $sections = SystemCheck::run();
        $this->render('admin/system', [
            'title'    => 'System',
            'sections' => $sections,
            'summary'  => SystemCheck::summary($sections),
        ]);
    }
}
