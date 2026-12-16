<?php

namespace App\Command;

use App\Legacy\CustomerImporter;
use App\Legacy\CustomerProposal;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Übernahme der Altsystem-Kunden in zwei Schritten (Daten bleiben lokal unter var/, nicht im Repository):
 *   1. Vorschlag:  php bin/console app:altsystem:kunden 1 --quelle=/pfad/zum/altsystem [--seit=2024-01-01]
 *                  → var/altsystem-import/kunden-1.json und .md (Bericht mit allen Fällen zum Prüfen)
 *      Entscheidungen (werden gespeichert und bei jedem neuen Vorschlag wieder angewandt):
 *                  --zuordnen=KNR:KONTO-ID   --neu=KNR   --auslassen=KNR   (mehrfach möglich)
 *   2. Übernahme:  php bin/console app:altsystem:kunden 1 --uebernehmen
 */
#[AsCommand(name: 'app:altsystem:kunden', description: 'Altsystem-Kunden den FlyRes-Konten zuordnen (Vorschlag) und Kundendaten uebernehmen')]
final class LegacyCustomerCommand extends Command
{
    /** Stellt den Befehl mit Datenbank, Importer und Projektpfad bereit. */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CustomerImporter $importer,
        private readonly Connection $db,
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    /** Beschreibt Argumente und Optionen. */
    protected function configure(): void
    {
        $this
            ->addArgument('mandant', InputArgument::REQUIRED, 'Mandanten-ID (clientid), z. B. 1')
            ->addOption('quelle', null, InputOption::VALUE_REQUIRED, 'Altsystem-Verzeichnis (mit Unterordner daten/) – fuer den Vorschlag')
            ->addOption('seit', null, InputOption::VALUE_REQUIRED, 'Kunden ohne Konto nur uebernehmen, wenn seitdem aktiv', '2024-01-01')
            ->addOption('zuordnen', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Entscheidung KNR:KONTO-ID')
            ->addOption('neu', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Entscheidung: KNR bekommt ein neues Konto ohne Login')
            ->addOption('auslassen', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Entscheidung: KNR nicht uebernehmen')
            ->addOption('archiv', null, InputOption::VALUE_NONE, 'Altkunden mit Flügen für die Historie übernehmen (gelöschtes Konto)')
            ->addOption('uebernehmen', null, InputOption::VALUE_NONE, 'Vorschlag aus der Datei uebernehmen')
            ->addOption('ja', null, InputOption::VALUE_NONE, 'Ohne Rueckfrage uebernehmen')
            ->addOption('benutzer', null, InputOption::VALUE_REQUIRED, 'Wird als "angelegt von" eingetragen', 'altsystem-import');
    }

    /** Erstellt den Vorschlag (mit gespeicherten Entscheidungen) oder übernimmt ihn. */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io   = new SymfonyStyle($input, $output);
        $cid  = (int) $input->getArgument('mandant');
        $base = $this->projectDir . "/var/altsystem-import/kunden-{$cid}";
        $accounts = $this->accounts($cid);
        if (!$accounts) {
            $io->error("Mandant {$cid} hat keine Konten – falsche Mandanten-ID?");

            return Command::FAILURE;
        }

        if ($input->getOption('uebernehmen')) {
            return $this->apply($io, $cid, $base . '.json', (bool) $input->getOption('ja'), (string) $input->getOption('benutzer'));
        }

        $src = rtrim((string) $input->getOption('quelle'), '/');
        if ($src === '' || !is_file($src . '/daten/piloten.DBF')) {
            $io->error('Bitte mit --quelle das Altsystem-Verzeichnis angeben (mit daten/piloten.DBF).');

            return Command::FAILURE;
        }
        $decisions = $this->decisions($base . '-entscheidungen.json', $input, $io);
        $p = (new CustomerProposal($src, $accounts, (string) $input->getOption('seit'), $decisions, (bool) $input->getOption('archiv')))->build();
        $p['meta']['mandant'] = $cid;

        @mkdir(dirname($base), 0775, true);
        file_put_contents($base . '.json', json_encode($p, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        file_put_contents($base . '.md', self::report($p, array_column($accounts, null, 'id')));

        $io->success(['Vorschlag erstellt.', 'Bericht: ' . $base . '.md', 'Übernehmen mit: php bin/console app:altsystem:kunden ' . $cid . ' --uebernehmen']);
        $io->listing(self::counts($p));

        return Command::SUCCESS;
    }

    /** Übernimmt die Vorschlagsdatei nach Rückfrage (zeigt Datenbank-Host und -Name). */
    private function apply(SymfonyStyle $io, int $cid, string $file, bool $yes, string $user): int
    {
        if (!is_file($file)) {
            $io->error("Keine Vorschlagsdatei {$file} – zuerst ohne --uebernehmen ausführen.");

            return Command::FAILURE;
        }
        $p = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        if ((int) ($p['meta']['mandant'] ?? 0) !== $cid) {
            $io->error('Die Vorschlagsdatei gehört zu einem anderen Mandanten.');

            return Command::FAILURE;
        }
        $params = $this->db->getParams();
        $io->writeln(sprintf('Ziel-Datenbank: <info>%s</info> auf <info>%s</info>, Mandant %d', $params['dbname'] ?? '?', $params['host'] ?? '?', $cid));
        $io->listing(self::counts($p));
        if (!$yes && !$io->confirm('Jetzt übernehmen? (Vorhandenes bleibt unverändert)', false)) {
            $io->warning('Abgebrochen – nichts geändert.');

            return Command::FAILURE;
        }
        $stats = $this->importer->import($cid, $p, $user);
        $io->table(['an vorhandenes Konto', 'neues Konto (ohne Login)', 'Archiv: an gelöschtes Konto', 'Archiv: neues gelöschtes Konto', 'schon übernommen', 'Kundennummer belegt'],
            [[$stats['verknuepft'], $stats['neu'], $stats['archiv'], $stats['archiv_neu'], $stats['vorhanden'], $stats['nummer_belegt']]]);
        $io->success('Übernommen.');

        return Command::SUCCESS;
    }

    /** @return list<array{id: int, firstname: ?string, lastname: ?string, email: ?string, deleted: bool}> alle Konten des Mandanten */
    private function accounts(int $cid): array
    {
        $rows = $this->em->createQuery('SELECT a.id, a.firstname, a.lastname, a.email, a.isDeleted FROM App\Entity\FresAccounts a WHERE a.clientid = :c')
            ->setParameter('c', $cid)->getArrayResult();

        return array_map(static fn ($a) => ['id' => (int) $a['id'], 'firstname' => $a['firstname'], 'lastname' => $a['lastname'],
            'email' => $a['email'], 'deleted' => (bool) $a['isDeleted']], $rows);
    }

    /** Liest die gespeicherten Entscheidungen, ergänzt die neuen aus den Optionen und speichert sie. */
    private function decisions(string $file, InputInterface $input, SymfonyStyle $io): array
    {
        $d = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
        $d += ['zuordnen' => [], 'neu' => [], 'auslassen' => []];
        foreach ((array) $input->getOption('zuordnen') as $z) {
            if (!preg_match('/^\s*(\w+)\s*:\s*(\d+)\s*$/', $z, $m)) {
                $io->warning("--zuordnen={$z} ignoriert (Format KNR:KONTO-ID).");
                continue;
            }
            $d['zuordnen'][$m[1]] = (int) $m[2];
            $d['neu'] = array_values(array_diff($d['neu'], [$m[1]]));
            $d['auslassen'] = array_values(array_diff($d['auslassen'], [$m[1]]));
        }
        foreach (['neu', 'auslassen'] as $kind) {
            foreach ((array) $input->getOption($kind) as $knr) {
                unset($d['zuordnen'][$knr]);
                $other = $kind === 'neu' ? 'auslassen' : 'neu';
                $d[$other] = array_values(array_diff($d[$other], [$knr]));
                $d[$kind] = array_values(array_unique([...$d[$kind], (string) $knr]));
            }
        }
        @mkdir(dirname($file), 0775, true);
        file_put_contents($file, json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return $d;
    }

    /** @return list<string> Anzahl je Status als lesbare Zeilen */
    private static function counts(array $p): array
    {
        $c = array_count_values(array_column($p['customers'], 'status'));
        $g = static fn (string $s) => $c[$s] ?? 0;

        return [
            ($g('mail') + $g('name') + $g('entschieden')) . ' an vorhandenes Konto (Mail ' . $g('mail') . ', Name ' . $g('name') . ', entschieden ' . $g('entschieden') . ')',
            $g('neu') . ' neue Konten ohne Login (Zugangsart „keiner")',
            ($g('konflikt') + $g('mehrdeutig')) . ' zu entscheiden (Konflikt ' . $g('konflikt') . ', mehrdeutig ' . $g('mehrdeutig') . ') – werden ausgelassen, bis entschieden',
            $g('archiv') . ' Altkunden mit Flügen fürs Archiv (gelöschtes Konto, nur Historie)',
            $g('alt') . ' Altkunden (vor ' . $p['meta']['stichtag'] . ' zuletzt aktiv, nicht übernommen), ' . $g('ausgelassen') . ' bewusst ausgelassen',
            count($p['kontenOhneKunde']) . ' aktive FlyRes-Konten ohne Altsystem-Kunde',
        ];
    }

    /** Erstellt den lesbaren Bericht (Markdown) mit allen Fällen. */
    public static function report(array $p, array $accounts): string
    {
        $acc = static function (int $id) use ($accounts): string {
            $a = $accounts[$id] ?? null;

            return $a ? "#{$id} " . trim($a['firstname'] . ' ' . $a['lastname']) . ($a['email'] ? " <{$a['email']}>" : '') . ($a['deleted'] ? ' (gelöscht)' : '') : "#{$id}";
        };
        $esc = static fn (?string $v) => str_replace('|', '/', (string) $v);
        $by = [];
        foreach ($p['customers'] as $c) {
            $by[$c['status']][] = $c;
        }
        $o = ['# Altsystem-Übernahme Kunden – Vorschlag', '', 'Erstellt ' . $p['meta']['erstellt'] . ', Mandant ' . $p['meta']['mandant'] . ', Stichtag ' . $p['meta']['stichtag'] . '.', ''];
        foreach (self::counts($p) as $l) {
            $o[] = "- {$l}";
        }

        $o[] = '';
        $o[] = '## Zu entscheiden';
        $o[] = 'Entscheiden mit `--zuordnen=KNR:KONTO-ID`, `--neu=KNR` oder `--auslassen=KNR`.';
        $o[] = '';
        $o[] = '| KNR | Altsystem-Kunde | Mail | zuletzt aktiv | Fall | Kandidaten |';
        $o[] = '|---|---|---|---|---|---|';
        foreach (array_merge($by['konflikt'] ?? [], $by['mehrdeutig'] ?? []) as $c) {
            $fall = $c['status'] === 'konflikt' ? 'Konto hat schon ein anderer Altsystem-Kunde' : 'mehrere Konten passen';
            $o[] = "| {$c['knr']} | {$esc($c['name'])} | {$esc($c['email'])} | {$c['letzteAktivitaet']} | {$fall} | " . $esc(implode('<br>', array_map($acc, $c['kandidaten']))) . ' |';
        }

        $o[] = '';
        $o[] = '## Zuordnung über den Namen (bitte prüfen)';
        $o[] = '| KNR | Altsystem-Kunde | Altsystem-Mail | FlyRes-Konto |';
        $o[] = '|---|---|---|---|';
        foreach ($by['name'] ?? [] as $c) {
            $o[] = "| {$c['knr']} | {$esc($c['name'])} | {$esc($c['email'])} | {$esc($acc((int) $c['accountId']))} |";
        }

        $o[] = '';
        $o[] = '## Neue Konten ohne Login (Zugangsart „keiner")';
        $o[] = '| KNR | Altsystem-Kunde | Mail | zuletzt aktiv | Hinweis |';
        $o[] = '|---|---|---|---|---|';
        foreach ($by['neu'] ?? [] as $c) {
            $hint = $c['geloeschteKonten'] ? 'gelöschtes Konto: ' . implode(', ', array_map($acc, $c['geloeschteKonten'])) : ($c['data']['company'] && !$c['data']['firstname'] ? 'Firma/Verein' : '');
            $o[] = "| {$c['knr']} | {$esc($c['name'])} | {$esc($c['email'])} | {$c['letzteAktivitaet']} | {$esc($hint)} |";
        }

        if ($by['archiv'] ?? []) {
            $o[] = '';
            $o[] = '## Archiv: Altkunden mit Flügen (gelöschtes Konto, nur Historie)';
            $o[] = '| KNR | Altsystem-Kunde | zuletzt aktiv | FlyRes-Konto |';
            $o[] = '|---|---|---|---|';
            foreach ($by['archiv'] as $c) {
                $o[] = "| {$c['knr']} | {$esc($c['name'])} | {$c['letzteAktivitaet']} | " . ($c['accountId'] ? $esc($acc((int) $c['accountId'])) : 'neues gelöschtes Konto') . ' |';
            }
        }

        $o[] = '';
        $o[] = '## Zuordnung über die Mailadresse';
        $o[] = '| KNR | Altsystem-Kunde | FlyRes-Konto |';
        $o[] = '|---|---|---|';
        foreach (array_merge($by['mail'] ?? [], $by['entschieden'] ?? []) as $c) {
            $o[] = "| {$c['knr']} | {$esc($c['name'])} | {$esc($acc((int) $c['accountId']))}" . ($c['status'] === 'entschieden' ? ' *(entschieden)*' : '') . ' |';
        }

        $o[] = '';
        $o[] = '## Aktive FlyRes-Konten ohne Altsystem-Kunde';
        foreach ($p['kontenOhneKunde'] as $a) {
            $o[] = "- {$esc($acc((int) $a['id']))}";
        }

        return implode("\n", $o) . "\n";
    }
}
