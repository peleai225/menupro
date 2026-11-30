<?php

namespace App\Http\Controllers;

use App\Support\PrivateDocuments;
use Symfony\Component\HttpFoundation\Response;

/**
 * Affiche une pièce justificative via un lien signé temporaire (PrivateDocuments::url).
 * La signature (middleware « signed ») garantit que le chemin n'a pas été modifié.
 */
class PrivateDocumentController extends Controller
{
    public function show(string $p): Response
    {
        $path = PrivateDocuments::decodePath($p);
        abort_unless($path, 404);

        return PrivateDocuments::response($path);
    }
}
