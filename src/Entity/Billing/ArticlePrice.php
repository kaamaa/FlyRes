<?php

namespace App\Entity\Billing;

use Doctrine\ORM\Mapping as ORM;

/**
 * Artikelpreis (netto) ab einem Datum, optional je Preisgruppe (null = Standard). Nie ueberschreiben:
 * neuer Preis = neue Zeile.
 */
#[ORM\Entity]
#[ORM\Table(name: 'fres_article_price')]
#[ORM\Index(name: 'idx_article_price_lookup', columns: ['article_id', 'valid_from'])]
#[ORM\Index(name: 'idx_article_price_client', columns: ['clientid'])]
#[ORM\HasLifecycleCallbacks]
class ArticlePrice
{
    use BillingAuditTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'clientid', type: 'integer')]
    private int $clientid;

    #[ORM\ManyToOne(targetEntity: Article::class)]
    #[ORM\JoinColumn(name: 'article_id', referencedColumnName: 'id', nullable: false)]
    private Article $article;

    #[ORM\ManyToOne(targetEntity: PriceGroup::class)]
    #[ORM\JoinColumn(name: 'price_group_id', referencedColumnName: 'id', nullable: true)]
    private ?PriceGroup $priceGroup = null;

    #[ORM\Column(name: 'valid_from', type: 'date_immutable')]
    private \DateTimeImmutable $validFrom;

    #[ORM\Column(name: 'price_net', type: 'decimal', precision: 12, scale: 5)]
    private string $priceNet;

    #[ORM\Column(name: 'vat_rate', type: 'decimal', precision: 5, scale: 2, options: ['default' => '19.00'])]
    private string $vatRate = '19.00';

    public function __construct(Article $article, ?PriceGroup $group, \DateTimeImmutable $validFrom, string $priceNet, string $vatRate = '19.00')
    {
        $this->clientid   = $article->getClientid();
        $this->article    = $article;
        $this->priceGroup = $group;
        $this->validFrom  = $validFrom;
        $this->priceNet   = $priceNet;
        $this->vatRate    = $vatRate;
    }

    public function getId(): ?int { return $this->id; }
    public function getClientid(): int { return $this->clientid; }
    public function getArticle(): Article { return $this->article; }
    public function getPriceGroup(): ?PriceGroup { return $this->priceGroup; }
    public function getValidFrom(): \DateTimeImmutable { return $this->validFrom; }
    public function getPriceNet(): string { return $this->priceNet; }
    public function getVatRate(): string { return $this->vatRate; }
}
