<?php

namespace App\Service;

use App\Enum\ReportStateEnum;
use App\Repository\ReportRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Služba pro obohacování dat o HTML komponenty
 * Používá se v API controllerech
 */
class DataEnricherService {
	private const STAVY_PRO_ZPRACOVANI = ['Přidělený', 'Vystavený'];
	private const HLASENI_ODESLANE_STAVY = ['send', 'submitted', 'approved'];
	private const STAVY_ZPRACOVANE = ['Provedený', 'Předaný KKZ', 'Zaúčtovaný'];

	public function __construct(
		private ZnackaService $znackaService,
		private TimService $timService,
		private TransportIconService $transportIconService,
		private ReportRepository $reportRepository,
		private EntityManagerInterface $entityManager
	) {
	}

	/**
	 * Obohatí data seznamu příkazů
	 */
	public function enrichPrikazyList( array $prikazy ): array {
		$prikazy = array_map( [ $this, 'enrichPrikazData' ], $prikazy );

		// Hromadně zpracovat stavy hlášení
		$idZpMap = []; // id_zp => stav příkazu
		foreach ( $prikazy as $prikaz ) {
			$idZp = (int) ( $prikaz['ID_Znackarske_Prikazy'] ?? 0 );
			if ( $idZp !== 0 ) { // záporné ID = cestovní příkaz (CP)
				$idZpMap[ $idZp ] = $prikaz['Stav_ZP_Naz'] ?? '';
			}
		}

		$this->syncReportStates( $idZpMap );
		$reportStates = $this->reportRepository->getReportStatesForOrders( array_keys( $idZpMap ) );

		foreach ( $prikazy as &$prikaz ) {
			$idZp = (int) ( $prikaz['ID_Znackarske_Prikazy'] ?? 0 );
			$prikaz['Stav_Virtualni'] = $this->resolveVirtualniStav(
				$prikaz['Stav_ZP_Naz'] ?? '',
				$reportStates[ $idZp ] ?? null
			);
		}

		return $prikazy;
	}

	/**
	 * Obohatí jednotlivý příkaz v seznamu
	 */
	private function enrichPrikazData( array $prikaz, bool $forPdf = false ): array {
		// Nahradí ikony v popisu příkazu
		if ( isset( $prikaz['Popis_ZP'] ) ) {
			$prikaz['Popis_ZP'] = $this->replaceIconsInText( $prikaz['Popis_ZP'], $forPdf );
		}

		// Můžeme přidat další pole podle potřeby
		if ( isset( $prikaz['Poznamka'] ) ) {
			$prikaz['Poznamka'] = $this->replaceIconsInText( $prikaz['Poznamka'], $forPdf );
		}

		return $prikaz;
	}

	/**
	 * Obohatí detail příkazu s předměty
	 */
	public function enrichPrikazDetail( array $detail, bool $forPdf = false ): array {
		// Obohatí hlavičku
		if ( isset( $detail['head'] ) && isset( $detail['head']['Popis_ZP'] ) ) {
			$detail['head']['Popis_ZP'] = $this->replaceIconsInText( $detail['head']['Popis_ZP'], $forPdf );
		}

		// Virtuální stav (klíč má různý case v seznamu vs detailu)
		$idZp = $detail['head']['ID_Znackarske_Prikazy'] ?? $detail['head']['ID_Znackarske_prikazy'] ?? null;
		if ( $idZp !== null ) {
			$idZp = (int) $idZp;
			$stavZp = $detail['head']['Stav_ZP_Naz'] ?? '';

			$this->syncReportStates( [ $idZp => $stavZp ] );
			$reportStates = $this->reportRepository->getReportStatesForOrders( [ $idZp ] );

			$detail['head']['Stav_Virtualni'] = $this->resolveVirtualniStav(
				$stavZp,
				$reportStates[ $idZp ] ?? null
			);
		}

		// U příkazů typu S (ZP-I) vrací INSYZ ve slotu úseků dataset servisních TIMů
		// (procedura trasy.ZP_ServTIM). Má jiné sloupce – do tabulky úseků nepatří.
		$detail['servis_timy'] = [];
		if ( isset( $detail['useky'] ) && is_array( $detail['useky'] ) && $this->jeServisniTimDataset( $detail['useky'] ) ) {
			$detail['servis_timy'] = $detail['useky'];
			$detail['useky']       = [];
		}

		// U příkazů typu J (ZP-J) je ve stejném slotu seznam činností k vykázání.
		// Taky nemá ani Kod_ZU, ani barvu či délku – v tabulce úseků by shodil detail i tisk.
		$detail['cinnosti'] = [];
		if ( isset( $detail['useky'] ) && is_array( $detail['useky'] ) && $this->jeCinnostiDataset( $detail['useky'] ) ) {
			$detail['cinnosti'] = $detail['useky'];
			$detail['useky']    = [];
		}

		// Obohatí useky
		if ( isset( $detail['useky'] ) && is_array( $detail['useky'] ) ) {
			$detail['useky'] = array_map( function ( $usek ) use ( $forPdf ) {
				// Značka úseku
				$usek['Znacka_HTML'] = $this->znackaService->znacka(
					$usek['Barva_Kod'] ?? null,
					( $usek['Druh_Odbocky_Kod'] ?? null ) ?: ( $usek['Druh_Znaceni_Kod'] ?? null ) ?: null,
					$usek['Druh_Presunu'] ?? null,
					24,
					$forPdf
				);

				// Název úseku s ikonami
				if ( isset( $usek['Nazev_ZU'] ) ) {
					$usek['Nazev_ZU'] = $this->replaceIconsInText( $usek['Nazev_ZU'], $forPdf );
				}

				return $usek;
			}, $detail['useky'] );
		}

		// U ZP-J vrací INSYZ ve slotu předmětů popis jiné činnosti (ID_ZP_JinCin) – žádný TIM
		// ani předmět. Bez oddělení skončí v tabulce TIMů a shodí tisk kontrolního formuláře.
		$detail['jine_cinnosti'] = [];
		if ( isset( $detail['predmety'] ) && is_array( $detail['predmety'] ) && $this->jeJinaCinnostDataset( $detail['predmety'] ) ) {
			$detail['jine_cinnosti'] = $detail['predmety'];
			$detail['predmety']      = [];
		}

		// Obohatí předměty
		if ( isset( $detail['predmety'] ) ) {
			$detail['predmety'] = array_map( function ( $predmet ) use ( $forPdf ) {
				$predmet['Tim_HTML'] = '';

				// Činnost u ZP-I drží Co_Provest, nikdy Stav_TIM (Michal Markoš: „Stav TIM ignorovat.").
				// Stejné pravidlo jako cinnostPredmetu() na frontendu.
				$predmet['Cinnost'] = str_starts_with( (string) ( $predmet['Co_Provest'] ?? '' ), 'Zrušit' )
					? 'odinstalace'
					: 'instalace';

				// Značka podle barvy
				$predmet['Znacka_HTML'] = $this->znackaService->znacka(
					$predmet['Barva_Kod'] ?? null,
					( $predmet['Druh_Odbocky_Kod'] ?? null ) ?: ( $predmet['Druh_Znaceni_Kod'] ?? null ) ?: null,
					$predmet['Druh_Presunu'] ?? null,
					24,
					$forPdf
				);

				// Náhledy TIM – stačí jakýkoli vyplněný řádek. INSYZ nechává Radek1 prázdný
				// třeba u doplňkových směrovek (INSYZ-280, TIM BN393a), a podle Radek1 samotného
				// by takový předmět zůstal bez náhledu.
				$radky = $this->timService->getItemLines( $predmet );

				if ( $radky ) {
					$predmet['Tim_HTML'] = $this->timService->timPreview( $predmet, $forPdf );
				}

				// Řádky textu včetně meziřádků pro PDF kontrolního formuláře – stejné pořadí
				// a pravidla jako náhled TIM, text už escapovaný s ikonami
				$predmet['Radky_Textu'] = array_map( fn ( $radek ) => [
					'text'      => $this->replaceIconsInText( $radek['text'], $forPdf ),
					'km'        => $radek['km'] ? (float) $radek['km'] : null,
					'meziradek' => $radek['meziradek'],
				], $radky );

				// Název TIM s ikonami
				if ( isset( $predmet['Naz_TIM'] ) ) {
					$predmet['Naz_TIM'] = $this->replaceIconsInText( $predmet['Naz_TIM'], $forPdf );
				}

				// Texty TIM s ikonami
				if ( isset( $predmet['Radek1'] ) ) {
					$predmet['Radek1'] = $this->replaceIconsInText( $predmet['Radek1'], $forPdf );
				}
				if ( isset( $predmet['Radek2'] ) ) {
					$predmet['Radek2'] = $this->replaceIconsInText( $predmet['Radek2'], $forPdf );
				}
				if ( isset( $predmet['Radek3'] ) ) {
					$predmet['Radek3'] = $this->replaceIconsInText( $predmet['Radek3'], $forPdf );
				}

				return $predmet;
			}, $detail['predmety'] );
		}

		return $detail;
	}

	/**
	 * Rozpozná dataset servisních TIMů (ZP_ServTIM) vrácený ve slotu úseků.
	 *
	 * Servisní řádky nemají Kod_ZU ani Barva_Kod (a tedy ani značku či délku),
	 * zato nesou EvCi_TIM a servisní texty TIM_Text / Popis.
	 */
	private function jeServisniTimDataset( array $rows ): bool {
		$prvni = reset( $rows );

		if ( ! is_array( $prvni ) ) {
			return false;
		}

		return array_key_exists( 'EvCi_TIM', $prvni ) && ! array_key_exists( 'Kod_ZU', $prvni );
	}

	/**
	 * Rozpozná dataset činností ZP-J vrácený ve slotu úseků.
	 *
	 * Řádky nesou ID_Cinnost a popis činnosti, nemají Kod_ZU ani barvu a délku.
	 */
	private function jeCinnostiDataset( array $rows ): bool {
		$prvni = reset( $rows );

		if ( ! is_array( $prvni ) ) {
			return false;
		}

		return array_key_exists( 'ID_Cinnost', $prvni ) && ! array_key_exists( 'Kod_ZU', $prvni );
	}

	/**
	 * Rozpozná dataset jiné činnosti ZP-J vrácený ve slotu předmětů.
	 *
	 * Nese ID_ZP_JinCin a Popis_JinCin (duplikát popisu v hlavičce), nemá EvCi_TIM.
	 */
	private function jeJinaCinnostDataset( array $rows ): bool {
		$prvni = reset( $rows );

		if ( ! is_array( $prvni ) ) {
			return false;
		}

		return array_key_exists( 'ID_ZP_JinCin', $prvni ) && ! array_key_exists( 'EvCi_TIM', $prvni );
	}

	/**
	 * Určí virtuální stav příkazu na základě stavu v INSYZ a stavu hlášení.
	 */
	private function resolveVirtualniStav( string $stavZp, ?string $reportState ): string {
		if (
			in_array( $stavZp, self::STAVY_PRO_ZPRACOVANI, true ) &&
			$reportState !== null &&
			in_array( $reportState, self::HLASENI_ODESLANE_STAVY, true )
		) {
			return 'Odeslaný';
		}

		return $stavZp;
	}

	/**
	 * Hromadná synchronizace stavů hlášení na základě INSYZ.
	 * Pokud příkaz postoupil na Provedený/Předaný KKZ/Zaúčtovaný
	 * a hlášení je ve stavu submitted, automaticky ho přepne na approved.
	 *
	 * @param array<int, string> $idZpToStav mapa id_zp => stav příkazu v INSYZ
	 */
	private function syncReportStates( array $idZpToStav ): void {
		// Filtrovat jen zpracované stavy
		$zpracovane = array_filter( $idZpToStav, fn( $stav ) => in_array( $stav, self::STAVY_ZPRACOVANE, true ) );
		if ( empty( $zpracovane ) ) {
			return;
		}

		$reports = $this->reportRepository->findBy( [
			'idZp'  => array_keys( $zpracovane ),
			'state' => ReportStateEnum::SUBMITTED,
		] );

		if ( empty( $reports ) ) {
			return;
		}

		foreach ( $reports as $report ) {
			$report->setState( ReportStateEnum::APPROVED );
			$report->addHistoryEntry(
				'auto_approved',
				0,
				'Automaticky schváleno na základě stavu příkazu v INSYZ: ' . $zpracovane[ $report->getIdZp() ]
			);
		}

		$this->entityManager->flush();
	}

	/**
	 * Nahradí zkratky v textu za ikony
	 * Nahrazuje pouze dopravní ikony ve formátu &TAG
	 */
	private function replaceIconsInText( ?string $text, bool $forPdf = false ): string {
		if ( empty( $text ) ) {
			return '';
		}

		// Nahraď dopravní ikony (&BUS, &ŽST, atd.)
		return $this->transportIconService->replaceIconsInText( $text, 10, false, $forPdf );
	}
}