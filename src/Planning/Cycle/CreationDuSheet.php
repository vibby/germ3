<?php

namespace App\Planning\Cycle;

use App\Planning\Trimestre\GenerateurTrimestre;
use App\Planning\Trimestre\PeriodeTrimestre;

/** J-90 : le Google Sheet du trimestre, copié du précédent s'il est relié, sinon vierge. */
final class CreationDuSheet implements EtapeDuCycle
{
    public function __construct(private readonly GenerateurTrimestre $generateur)
    {
    }

    public function code(): string
    {
        return 'sheet';
    }

    public function executer(PeriodeTrimestre $periode): string
    {
        if (null !== $existant = $this->generateur->trimestreDe($periode)) {
            return sprintf('le Google Sheet « %s » était déjà relié.', $existant->getLibelle());
        }
        $precedent = $this->generateur->trimestreDe($periode->precedent());
        if (null !== $precedent && $this->generateur->periodeSuivante($precedent)?->code() === $periode->code()) {
            $nouveau = $this->generateur->generer($precedent);

            return sprintf('Google Sheet « %s » créé à partir de « %s ».', $nouveau->getLibelle(), $precedent->getLibelle());
        }
        $nouveau = $this->generateur->genererVierge($periode);

        return sprintf('Google Sheet vierge « %s » créé.', $nouveau->getLibelle());
    }
}
