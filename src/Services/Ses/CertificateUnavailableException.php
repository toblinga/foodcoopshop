<?php
declare(strict_types=1);

namespace App\Services\Ses;

/**
 * Das Signaturzertifikat von Amazon kann gerade nicht geladen werden (Netz, HTTP-Fehler, kaputtes PEM).
 * Das ist keine Aussage ueber die Nachricht selbst: der Endpunkt antwortet mit 503, damit SNS wiederholt.
 */
class CertificateUnavailableException extends \RuntimeException
{
}
