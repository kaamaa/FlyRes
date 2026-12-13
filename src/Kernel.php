<?php

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function boot(): void
    {
        // Flugschule in Deutschland: alle Zeiten (Buchungen, Storno, Loeschzeitpunkte) in deutscher
        // Ortszeit – unabhaengig von der php.ini. Auf dem Server ist das bereits so eingestellt;
        // lokal (ServBay) steht die php.ini auf UTC und wird von ServBay ueberschrieben.
        date_default_timezone_set('Europe/Berlin');
        parent::boot();
    }
}
