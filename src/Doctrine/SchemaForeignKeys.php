<?php

namespace App\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Doctrine\ORM\Tools\ToolEvents;

/**
 * Fremdschluessel auf einfachen ID-Spalten fuer Doctrines Schema-Werkzeuge.
 *
 * Viele Verweise sind im Mapping nur Integer-Felder, z. B. clientid oder aircraftID. Doctrine kennt
 * Fremdschluessel aber nur an Assoziationen (ManyToOne). Ohne diese Liste wuerde
 * `doctrine:schema:update --dump-sql` die echten Fremdschluessel der Datenbank zum Loeschen vorschlagen,
 * und das Test-Schema haette keine Fremdschluessel.
 *
 * Laeuft NUR in Doctrines Schema-Werkzeugen (SchemaTool), nie bei normalen Abfragen.
 * Quelle der Wahrheit ist die Datenbank: sql/2026-12-fremdschluessel-2-schema.sql.
 * Fremdschluessel an Assoziationen, z. B. FresUserlicences::$user, erzeugt Doctrine selbst. Sie
 * stehen deshalb nicht hier.
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchema)]
final class SchemaForeignKeys
{
    /** Tabellennamen wie im Mapping (#[ORM\Table]). */
    private const CLIENT   = 'FRes_client';
    private const ACCOUNTS = 'FRes_accounts';

    /**
     * Tabelle (klein geschrieben) => [Name => [Spalte, Zieltabelle]]. Die Zielspalte ist immer id,
     * das Verhalten immer RESTRICT.
     *
     * @var array<string, array<string, array{0: string, 1: string}>>
     */
    public const FOREIGN_KEYS = [
        'fres_booking' => [
            'fk_booking_clientid'             => ['clientid', self::CLIENT],
            'fk_booking_aircraftid'           => ['aircraftID', 'FRes_aircraft'],
            'fk_booking_airfieldid'           => ['airfieldID', 'FRes_airfield'],
            'fk_booking_flightpurposeid'      => ['flightPurposeID', 'FRes_flightPurpose'],
            'fk_booking_owner_user_id'        => ['owner_user_id', self::ACCOUNTS],
            'fk_booking_flightinstructor'     => ['flightinstructor', self::ACCOUNTS],
            'fk_booking_created_by_user_id'   => ['created_by_user_id', self::ACCOUNTS],
            'fk_booking_updated_by_user_id'   => ['updated_by_user_id', self::ACCOUNTS],
            'fk_booking_cancelled_by_user_id' => ['cancelled_by_user_id', self::ACCOUNTS],
        ],
        'fres_accounts'        => ['fk_accounts_clientid' => ['clientid', self::CLIENT]],
        'fres_aircraft'        => [
            'fk_aircraft_clientid'     => ['clientid', self::CLIENT],
            'fk_aircraft_aircrafttype' => ['aircrafttype', 'FRes_aircraftType'],
        ],
        'fres_aircrafttype'    => ['fk_aircrafttype_clientid' => ['clientid', self::CLIENT]],
        'fres_fi_availability' => ['fk_fi_availability_clientid' => ['clientid', self::CLIENT]],
        'fres_note'            => ['fk_note_clientid' => ['clientid', self::CLIENT]],
        'fres_userlicences'    => ['fk_userlicences_clientid' => ['clientid', self::CLIENT]],

        // Abrechnung, Stammdaten (sql/2026-12-abrechnung-stammdaten.sql)
        'fres_client_billing'   => ['fk_client_billing_clientid' => ['clientid', self::CLIENT]],
        'fres_price_group'      => ['fk_price_group_clientid' => ['clientid', self::CLIENT]],
        'fres_flight_type'      => [
            'fk_flight_type_clientid'      => ['clientid', self::CLIENT],
            'fk_flight_type_flightpurpose' => ['flight_purpose_id', 'FRes_flightPurpose'],
        ],
        'fres_aircraft_rate'    => [
            'fk_aircraft_rate_clientid' => ['clientid', self::CLIENT],
            'fk_aircraft_rate_aircraft' => ['aircraft_id', 'FRes_aircraft'],
        ],
        'fres_instructor_rate'  => [
            'fk_instructor_rate_clientid' => ['clientid', self::CLIENT],
            'fk_instructor_rate_account'  => ['instructor_account_id', self::ACCOUNTS],
            'fk_instructor_rate_pilot'    => ['pilot_account_id', self::ACCOUNTS],
        ],
        'fres_invoice'          => [
            'fk_invoice_clientid'     => ['clientid', self::CLIENT],
            'fk_invoice_account'      => ['account_id', self::ACCOUNTS],
            'fk_invoice_run'          => ['run_id', 'fres_billing_run'],
            'fk_invoice_cancelled_by' => ['cancelled_by_id', 'fres_invoice'],
        ],
        'fres_invoice_line'     => [
            'fk_invoice_line_invoice' => ['invoice_id', 'fres_invoice'],
            'fk_invoice_line_flight'  => ['flight_id', 'fres_flight'],
            'fk_invoice_line_article' => ['article_id', 'fres_article'],
            'fk_invoice_line_item'    => ['account_item_id', 'fres_account_item'],
            'fk_invoice_line_special' => ['special_rate_id', 'fres_special_rate'],
        ],
        'fres_account_mail'     => [
            'fk_account_mail_account'  => ['account_id', self::ACCOUNTS],
            'fk_account_mail_clientid' => ['clientid', self::CLIENT],
        ],
        'fres_mail_verification' => [
            'fk_mail_verification_account'  => ['account_id', self::ACCOUNTS],
            'fk_mail_verification_clientid' => ['clientid', self::CLIENT],
        ],
        'fres_special_rate'     => [
            'fk_special_rate_clientid' => ['clientid', self::CLIENT],
            'fk_special_rate_aircraft' => ['aircraft_id', 'FRes_aircraft'],
        ],
        'fres_special_rate_account' => [
            'fk_special_rate_acc_rate'    => ['special_rate_id', 'fres_special_rate'],
            'fk_special_rate_acc_account' => ['account_id', self::ACCOUNTS],
        ],
        'fres_account_item'     => [
            'fk_item_clientid' => ['clientid', self::CLIENT],
            'fk_item_account'  => ['account_id', self::ACCOUNTS],
            'fk_item_article'  => ['article_id', 'fres_article'],
            'fk_item_invoice'  => ['invoice_id', 'fres_invoice'],
        ],
        'fres_billing_run'      => [
            'fk_billing_run_clientid' => ['clientid', self::CLIENT],
        ],
        'fres_billing_airfield' => [
            'fk_billing_airfield_clientid' => ['clientid', self::CLIENT],
        ],
        'fres_month_check'      => [
            'fk_month_check_clientid' => ['clientid', self::CLIENT],
        ],
        'fres_invoice_counter'  => [
            'fk_invoice_counter_clientid' => ['clientid', self::CLIENT],
        ],
        'fres_ledger_entry'     => [
            'fk_ledger_clientid' => ['clientid', self::CLIENT],
            'fk_ledger_account'  => ['account_id', self::ACCOUNTS],
            'fk_ledger_invoice'  => ['invoice_id', 'fres_invoice'],
        ],
        'fres_account_discount' => [
            'fk_account_discount_clientid' => ['clientid', self::CLIENT],
            'fk_account_discount_account'  => ['account_id', self::ACCOUNTS],
        ],
        'fres_taxi_rule'        => [
            'fk_taxi_rule_clientid' => ['clientid', self::CLIENT],
            'fk_taxi_rule_aircraft' => ['aircraft_id', 'FRes_aircraft'],
        ],
        'fres_landing_fee_rule' => [
            'fk_landing_fee_clientid' => ['clientid', self::CLIENT],
            'fk_landing_fee_aircraft' => ['aircraft_id', 'FRes_aircraft'],
        ],
        'fres_article'          => ['fk_article_clientid' => ['clientid', self::CLIENT]],
        'fres_article_price'    => ['fk_article_price_clientid' => ['clientid', self::CLIENT]],
        'fres_account_billing'  => [
            'fk_account_billing_account'  => ['account_id', self::ACCOUNTS],
            'fk_account_billing_clientid' => ['clientid', self::CLIENT],
        ],

        // Flugbuch (sql/2026-12-flugbuch-1-schema.sql)
        'fres_flight' => [
            'fk_flight_clientid'         => ['clientid', self::CLIENT],
            'fk_flight_booking'          => ['booking_id', 'FRes_booking'],
            'fk_flight_aircraft'         => ['aircraft_id', 'FRes_aircraft'],
            'fk_flight_type'             => ['flight_type_id', 'fres_flight_type'],
            'fk_flight_pilot'            => ['pilot_account_id', self::ACCOUNTS],
            'fk_flight_invoice_account'  => ['invoice_account_id', self::ACCOUNTS],
            'fk_flight_invoice'          => ['invoice_id', 'fres_invoice'],
            'fk_flight_instructor'       => ['instructor_account_id', self::ACCOUNTS],
            'fk_flight_landing_fee_rule' => ['landing_fee_rule_id', 'fres_landing_fee_rule'],
        ],
    ];

    /**
     * Index-Namen der Verknuepfungstabellen (ManyToMany). Doctrine vergibt dort IDX_<Hash>,
     * und JoinTable hat kein Index-Attribut. Tabelle => [Spalte => Name in der Datenbank].
     */
    private const JOIN_TABLE_INDEXES = [
        'fres_aircrafttype2licences' => ['licenceid' => 'fk_aircrafttype2licences_licenceid'],
        'fres_user2functions'        => ['functionid' => 'fk_user2functions_functionid'],
    ];

    public function postGenerateSchema(GenerateSchemaEventArgs $args): void
    {
        foreach ($args->getSchema()->getTables() as $table) {
            $tableName = $table->getObjectName()->getUnqualifiedName()->getValue();
            $key       = strtolower($tableName);

            foreach (self::FOREIGN_KEYS[$key] ?? [] as $name => [$column, $foreignTable]) {
                $table->addForeignKeyConstraint($foreignTable, [$column], ['id'], [], $name);
            }

            foreach ($table->getIndexes() as $index) {
                $columns = $index->getIndexedColumns();
                if (count($columns) !== 1) {
                    continue;
                }
                $column    = $columns[0]->getColumnName()->getIdentifier()->getValue();
                $indexName = $index->getObjectName()->getIdentifier()->getValue();
                $target    = self::JOIN_TABLE_INDEXES[$key][$column] ?? self::implicitIndexName($key, $column);
                // Nur von Doctrine erzeugte Namen (IDX_<Hash>) angleichen, deklarierte nie.
                if ($target !== $indexName
                    && strcasecmp($indexName, self::implicitIndexName($tableName, $column)) === 0
                ) {
                    $table->renameIndex($indexName, $target);
                }
            }
        }
    }

    /**
     * Name, den DBAL einem automatisch erzeugten Index gibt (Table::_generateIdentifierName).
     * Der Hash haengt am Tabellennamen. Die Datenbank liefert ihn klein geschrieben, das Mapping
     * schreibt ihn gross (FRes_...). Ohne Angleichen schlaegt jeder Vergleich ein Umbenennen vor.
     */
    private static function implicitIndexName(string $table, string $column): string
    {
        return strtoupper('IDX_' . dechex(crc32($table)) . dechex(crc32($column)));
    }
}
