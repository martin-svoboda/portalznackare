<?php

namespace App\Tests\Service;

use App\Repository\ReportRepository;
use App\Service\DataEnricherService;
use App\Service\TimService;
use App\Service\TransportIconService;
use App\Service\ZnackaService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Seznam příkazů – stav hlášení i pro cestovní příkaz (CP), který INSYZ posílá se záporným ID (INSYZ-96).
 */
class DataEnricherServiceTest extends TestCase
{
    public function testCestovniPrikazSeZapornymIdDostaneStavHlaseni(): void
    {
        $reports = $this->createMock(ReportRepository::class);
        $reports->expects($this->once())
            ->method('getReportStatesForOrders')
            ->with([57251, -4])
            ->willReturn([-4 => 'send']);

        $service = new DataEnricherService(
            $this->createMock(ZnackaService::class),
            $this->createMock(TimService::class),
            $this->createMock(TransportIconService::class),
            $reports,
            $this->createMock(EntityManagerInterface::class)
        );

        $prikazy = $service->enrichPrikazyList([
            ['ID_Znackarske_Prikazy' => '57251', 'Druh_ZP' => 'O', 'Stav_ZP_Naz' => 'Přidělený'],
            ['ID_Znackarske_Prikazy' => '-4', 'Druh_ZP' => 'C', 'Stav_ZP_Naz' => 'Přidělený'],
        ]);

        $this->assertSame('Přidělený', $prikazy[0]['Stav_Virtualni']);
        $this->assertSame('Odeslaný', $prikazy[1]['Stav_Virtualni']);
    }
}
