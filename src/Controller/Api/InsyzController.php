<?php

namespace App\Controller\Api;

use App\Exception\PrikazAccessDeniedException;
use App\Repository\ReportRepository;
use App\Service\InsyzService;
use App\Service\DataEnricherService;
use App\Entity\User;
use Exception;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

#[Route('/api/insyz')]
class InsyzController extends AbstractController
{
    public function __construct(
        private InsyzService $insyzService,
        private DataEnricherService $dataEnricher,
        private ReportRepository $reportRepository
    ) {
    }

    /**
     * Ověření přihlašovacích údajů bez přihlášení – jen pro INSYZ tester (admin).
     * Běžným uživatelům by sloužil k neomezenému zkoušení hesel mimo throttling přihlášení.
     */
    #[Route('/login', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function login(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        
        if (!isset($data['email']) || !isset($data['hash'])) {
            return new JsonResponse(['message' => 'Vyžadované parametry: email, hash'], 400);
        }

        try {
            $intAdr = $this->insyzService->loginUser($data['email'], $data['hash']);
            
            return new JsonResponse([
                'success' => true,
                'int_adr' => $intAdr
            ]);
        } catch (Exception $e) {
            return new JsonResponse(['message' => $e->getMessage()], 401);
        }
    }

    #[Route('/user', methods: ['GET'])]
    public function getInsyzUser(Request $request): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse([
                'error' => 'Nepřihlášený uživatel'
            ], Response::HTTP_UNAUTHORIZED);
        }

        $vlastni = (int) $user->getIntAdr();
        $intAdr = (int) ($request->query->get('int_adr') ?: $vlastni);
        $isAdmin = $this->isAdmin($user);
        // Datum provedení ZP z hlášení – u značkaře bez kvalifikace k tomuto datu se detail
        // načte čerstvý mimo cache (viz InsyzService::getUser)
        $kvalifikaceKDatu = (string) $request->query->get('kvalifikace_k', '');
        $kvalifikaceKDatu = preg_match('/^\d{4}-\d{2}-\d{2}$/', $kvalifikaceKDatu) ? $kvalifikaceKDatu : null;

        try {
            // Vlastní profil a admin – plná data
            if ($intAdr === $vlastni || $isAdmin) {
                return new JsonResponse($this->insyzService->getUser($intAdr, $kvalifikaceKDatu));
            }

            // Kolega z týmu – jen s id_zp příkazu, na kterém jsou oba; zúžený profil
            $idZp = (int) $request->query->get('id_zp');
            if (!$idZp || !$this->jeClenemTymu($vlastni, $intAdr, $idZp)) {
                return new JsonResponse(['error' => 'K profilu tohoto značkaře nemáte přístup'], Response::HTTP_FORBIDDEN);
            }

            return new JsonResponse($this->insyzService->getUserForTeam($intAdr, $kvalifikaceKDatu));
        } catch (PrikazAccessDeniedException) {
            return new JsonResponse(['error' => 'K profilu tohoto značkaře nemáte přístup'], Response::HTTP_FORBIDDEN);
        } catch (Exception $e) {
            return new JsonResponse(['error' => $e->getMessage()], 500);
        }
    }

    private function isAdmin(User $user): bool
    {
        return $user->hasRole('ROLE_ADMIN') || $user->hasRole('ROLE_SUPER_ADMIN');
    }

    /**
     * Žadatel musí být na příkazu (getPrikaz to ověří) a hledaný značkař v jeho týmu:
     * v hlavičce příkazu (INT_ADR_*), nebo v týmu uloženého hlášení.
     */
    private function jeClenemTymu(int $zadatel, int $hledany, int $idZp): bool
    {
        $prikaz = $this->insyzService->getPrikaz($zadatel, $idZp);

        foreach ($prikaz['head'] ?? [] as $key => $value) {
            if (str_starts_with($key, 'INT_ADR') && (int) $value === $hledany) {
                return true;
            }
        }

        $report = $this->reportRepository->findOneBy(['idZp' => $idZp]);
        foreach ($report?->getTeamMembers() ?? [] as $clen) {
            if ((int) ($clen['INT_ADR'] ?? 0) === $hledany) {
                return true;
            }
        }

        return false;
    }

    #[Route('/prikazy', methods: ['GET'])]
    public function getPrikazy(Request $request): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse([
                'error' => 'Nepřihlášený uživatel'
            ], Response::HTTP_UNAUTHORIZED);
        }

        $year = $request->query->get('year');

        // Super admin může načíst příkazy jiného značkaře (INSYZ API Tester,
        // stahování mock dat). Běžný uživatel vidí vždy jen své příkazy.
        $intAdr = (int) $user->getIntAdr();
        $requestedIntAdr = $request->query->get('int_adr');
        if ($requestedIntAdr && $this->isGranted('ROLE_SUPER_ADMIN')) {
            $intAdr = (int) $requestedIntAdr;
        }

        try {
            $prikazy = $this->insyzService->getPrikazy($intAdr, $year ? (int) $year : null);

            // Obohatí data pouze pokud není raw parameter
            $raw = $request->query->get('raw');
            if (!$raw) {
                $prikazy = $this->dataEnricher->enrichPrikazyList($prikazy);
            }

            return new JsonResponse($prikazy);
        } catch (Exception $e) {
            return new JsonResponse(['message' => $e->getMessage()], 500);
        }
    }


    // Záporné ID = cestovní příkaz (CP) – INSYZ ho posílá z vlastní tabulky jako ID × -1
    #[Route('/prikaz/{id}', methods: ['GET'], requirements: ['id' => '-?\d+'])]
    public function getPrikaz(int $id, Request $request): JsonResponse
    {
        // Použít Symfony Security
        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse([
                'error' => 'Nepřihlášený uživatel'
            ], Response::HTTP_UNAUTHORIZED);
        }

        try {
            $prikaz = $this->insyzService->getPrikaz((int) $user->getIntAdr(), $id, $this->isAdmin($user));

            // Obohatí detail pouze pokud není raw parameter
            $raw = $request->query->get('raw');
            if (!$raw) {
                $prikaz = $this->dataEnricher->enrichPrikazDetail($prikaz);
            }

            return new JsonResponse($prikaz);
        } catch (PrikazAccessDeniedException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_FORBIDDEN);
        } catch (Exception $e) {
            return new JsonResponse(['error' => $e->getMessage()], 500);
        }
    }

    #[Route('/zp-useky/{id}', methods: ['GET'], requirements: ['id' => '-?\d+'])]
    public function getZpUseky(int $id): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse([
                'error' => 'Nepřihlášený uživatel'
            ], Response::HTTP_UNAUTHORIZED);
        }

        try {
            // Stejné oprávnění jako detail příkazu – člen týmu nebo admin (getPrikaz je cachovaný)
            $this->insyzService->getPrikaz((int) $user->getIntAdr(), $id, $this->isAdmin($user));

            $data = $this->insyzService->getZpUseky($id);
            return new JsonResponse($data);
        } catch (PrikazAccessDeniedException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_FORBIDDEN);
        } catch (Exception $e) {
            return new JsonResponse(['error' => $e->getMessage()], 500);
        }
    }

    #[Route('/sazby', methods: ['GET'])]
    public function getSazby(Request $request): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse([
                'error' => 'Nepřihlášený uživatel'
            ], Response::HTTP_UNAUTHORIZED);
        }

        $date = $request->query->get('date');
        
        try {
            // Načít sazby z INSYZ přes stored proceduru
            $sazby = $this->insyzService->getSazby($date);
            
            // Přidat datum do odpovědi pro kompatibilitu
            $sazby['date'] = $date ?: date('Y-m-d');
            
            return new JsonResponse($sazby);
        } catch (Exception $e) {
            return new JsonResponse(['error' => $e->getMessage()], 500);
        }
    }

    #[Route('/submit-report', methods: ['POST'])]
    public function submitReport(Request $request): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse([
                'error' => 'Nepřihlášený uživatel'
            ], Response::HTTP_UNAUTHORIZED);
        }

        $data = json_decode($request->getContent(), true);
        
        if (!isset($data['xml_data'])) {
            return new JsonResponse([
                'error' => 'Chybí parametr xml_data'
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $result = $this->insyzService->submitReportToInsyz($data['xml_data'], (string)$user->getIntAdr());
            
            return new JsonResponse([
                'success' => true,
                'message' => 'Hlášení bylo úspěšně odesláno do INSYZ',
                'result' => $result
            ]);
            
        } catch (Exception $e) {
            return new JsonResponse([
                'error' => 'Chyba při odesílání hlášení do INSYZ: ' . $e->getMessage()
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/export/batch-prikazy', methods: ['POST'])]
    public function exportBatchPrikazy(Request $request): JsonResponse
    {
        // Povolit pouze v dev prostředí
        if ($this->getParameter('kernel.environment') !== 'dev') {
            return new JsonResponse(['error' => 'Export je dostupný pouze ve vývojovém prostředí'], 403);
        }

        // Použít Symfony Security
        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse(['error' => 'Nepřihlášený uživatel'], 401);
        }

        $data = json_decode($request->getContent(), true);

        if (!isset($data['year'])) {
            return new JsonResponse(['error' => 'Vyžadovaný parametr: year'], 400);
        }

        try {
            // Super admin může exportovat data jiného značkaře (stahování mock dat).
            $intAdr = (int) $user->getIntAdr();
            if (!empty($data['int_adr']) && $this->isGranted('ROLE_SUPER_ADMIN')) {
                $intAdr = (int) $data['int_adr'];
            }

            $year = (int) $data['year'];

            // Seznam si načteme sami podle stejného INT_ADR a roku, pod kterým ukládáme.
            // Kdybychom brali seznam z požadavku, mohl by pocházet z jiného dotazu než
            // je INT_ADR v názvu souboru (uživatel mezitím změní parametry ve formuláři)
            // a do mock dat by se uložila data cizího značkaře.
            $prikazy = $this->insyzService->getPrikazy($intAdr, $year);

            if (empty($prikazy)) {
                return new JsonResponse([
                    'error' => sprintf('INSYZ nevrátil pro INT_ADR %d a rok %d žádné příkazy - nic k exportu.', $intAdr, $year)
                ], 404);
            }

            $exported = [];

            // Export seznamu příkazů
            $filesystem = new Filesystem();
            $exportDir = $this->getParameter('kernel.project_dir') . '/var/mock-data/api/insyz/prikazy';
            $filesystem->mkdir($exportDir);
            
            $prikazyFilepath = $exportDir . '/' . $intAdr . '-' . $year . '.json';
            file_put_contents($prikazyFilepath, json_encode($prikazy, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            $exported[] = 'Seznam příkazů ' . $year;
            
            // Export detailů a ZP úseků jednotlivých příkazů
            $detailDir = $this->getParameter('kernel.project_dir') . '/var/mock-data/api/insyz/prikaz';
            $usekyDir = $this->getParameter('kernel.project_dir') . '/var/mock-data/api/insyz/zp-useky';
            $filesystem->mkdir([$detailDir, $usekyDir]);

            $detailsExported = 0;
            $usekyExported = 0;
            $preskoceno = [];
            foreach ($prikazy as $prikaz) {
                if (isset($prikaz['ID_Znackarske_Prikazy'])) {
                    $id = $prikaz['ID_Znackarske_Prikazy'];

                    try {
                        // Načíst detail příkazu (surová data)
                        $detail = $this->insyzService->getPrikaz($intAdr, $id);

                        // Uložit detail
                        $detailFilepath = $detailDir . '/' . $id . '.json';
                        file_put_contents($detailFilepath, json_encode($detail, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

                        $detailsExported++;
                    } catch (Exception $e) {
                        // Pokračovat i při chybě u jednotlivého příkazu, ale nahlásit ji -
                        // typicky jde o příkaz, který danému značkaři nepatří.
                        $preskoceno[] = ($prikaz['Cislo_ZP'] ?? $id) . ': ' . $e->getMessage();
                    }

                    try {
                        // Načíst ZP úseky příkazu (surová data)
                        $useky = $this->insyzService->getZpUseky((int) $id);

                        // Prázdný výsledek neukládat - nepřepisovat případná existující data
                        if (!empty($useky)) {
                            $usekyFilepath = $usekyDir . '/' . $id . '.json';
                            file_put_contents($usekyFilepath, json_encode($useky, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

                            $usekyExported++;
                        }
                    } catch (Exception $e) {
                        // Pokračovat i při chybě u jednotlivého příkazu
                    }
                }
            }

            $exported[] = sprintf('Detaily %d příkazů', $detailsExported);
            $exported[] = sprintf('ZP úseky %d příkazů', $usekyExported);
            if ($preskoceno !== []) {
                $exported[] = sprintf('⚠️ Bez detailu zůstalo %d příkazů', count($preskoceno));
            }
            
            // Uložit metadata
            $metadata = [
                'exported_at' => date('Y-m-d H:i:s'),
                'environment' => $this->getParameter('kernel.environment'),
                'user_int_adr' => $intAdr,
                'year' => $year,
                'total_prikazy' => count($prikazy),
                'exported_details' => $detailsExported,
                'exported_zp_useky' => $usekyExported,
                'preskocene_prikazy' => $preskoceno,
                'exported_items' => $exported
            ];
            
            $metadataDir = $this->getParameter('kernel.project_dir') . '/var/mock-data';
            $metadataFile = $metadataDir . '/batch-export-metadata-' . date('Y-m-d-His') . '.json';
            file_put_contents($metadataFile, json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            
            return new JsonResponse([
                'success' => true,
                'message' => sprintf('INT_ADR %d, rok %d: exportováno %d příkazů, %d detailů a %d sad ZP úseků', $intAdr, $year, count($prikazy), $detailsExported, $usekyExported),
                'exported' => $exported,
                'preskocene_prikazy' => $preskoceno,
                'metadata_file' => basename($metadataFile)
            ]);
            
        } catch (Exception $e) {
            return new JsonResponse(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Univerzální export endpoint pro dev prostředí
     */
    
    #[Route('/export', methods: ['POST'])]
    public function exportData(Request $request): JsonResponse|BinaryFileResponse
    {
        // Povolit pouze v dev prostředí
        if ($this->getParameter('kernel.environment') !== 'dev') {
            return new JsonResponse(['error' => 'Export je dostupný pouze ve vývojovém prostředí'], 403);
        }

        $data = json_decode($request->getContent(), true);
        
        if (!isset($data['endpoint']) || !isset($data['response'])) {
            return new JsonResponse(['error' => 'Vyžadované parametry: endpoint, response'], 400);
        }

        try {
            $endpoint = $data['endpoint'];
            $responseData = $data['response'];
            $params = $data['params'] ?? [];
            
            // Vytvořit strukturu složek a název souboru
            $pathInfo = $this->determineExportPathFromData($endpoint, $params, $responseData);
            
            $filesystem = new Filesystem();
            $exportDir = $this->getParameter('kernel.project_dir') . '/var/mock-data/' . $pathInfo['dir'];
            $filesystem->mkdir($exportDir);
            
            $filepath = $exportDir . '/' . $pathInfo['filename'];
            file_put_contents($filepath, json_encode($responseData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            
            return new JsonResponse([
                'success' => true,
                'message' => 'Data byla úspěšně uložena na server',
                'filename' => $pathInfo['filename'],
                'path' => 'var/mock-data/' . $pathInfo['dir'] . '/' . $pathInfo['filename']
            ]);
            
        } catch (Exception $e) {
            return new JsonResponse(['error' => $e->getMessage()], 500);
        }
    }
    
    private function determineExportPathFromData(string $endpoint, array $params, array $responseData): array
    {
        // Převést endpoint na základní cestu
        $basePath = trim($endpoint, '/');
        
        // Rozpoznat typ endpointu a určit správnou strukturu
        if (str_contains($endpoint, '/user')) {
            // Pro user endpoint - získat INT_ADR z response dat
            $intAdr = $this->extractFromResponse($responseData, ['INT_ADR', 'int_adr', 'intAdr']);
            return [
                'dir' => 'api/insyz/user',
                'filename' => ($intAdr ?: 'data') . '.json'
            ];
        }
        
        if (str_contains($endpoint, '/prikazy')) {
            // Pro příkazy endpoint - jeden soubor na uživatele a rok
            $intAdr = $this->getUser()?->getIntAdr() ?? 'unknown';
            $year = $params['year'] ?? date('Y');
            return [
                'dir' => 'api/insyz/prikazy',
                'filename' => $intAdr . '-' . $year . '.json'
            ];
        }
        
        if (str_contains($endpoint, '/prikaz/') && !str_contains($endpoint, '/prikazy')) {
            // Pro detail příkazu - jeden soubor na příkaz
            $id = $params['id'] ?? $this->extractFromResponse($responseData, ['ID_Znackarske_Prikazy', 'id', 'ID']);
            return [
                'dir' => 'api/insyz/prikaz',
                'filename' => ($id ?: 'data') . '.json'
            ];
        }
        
        if (str_contains($endpoint, '/zp-useky/')) {
            $id = $params['id'] ?? $this->extractFromResponse($responseData, ['ID_Znackarske_Prikazy', 'ID_Znackarske_prikazy', 'id']);
            return [
                'dir' => 'api/insyz/zp-useky',
                'filename' => ($id ?: 'data') . '.json'
            ];
        }

        if (str_contains($endpoint, '/sazby')) {
            return [
                'dir' => 'api/insyz/sazby',
                'filename' => 'sazby-' . date('Y-m-d') . '.json'
            ];
        }

        // Default pro neznámé endpointy - vždy data.json
        $cleanPath = preg_replace('/\{[^}]+\}/', '', $basePath); // odstranit {parametry}
        $cleanPath = trim($cleanPath, '/');

        return [
            'dir' => $cleanPath,
            'filename' => 'data.json'
        ];
    }
    
    private function extractFromResponse(array $data, array $possibleKeys): ?string
    {
        // Pro multidataset strukturu - první dataset, první záznam
        if (isset($data[0]) && is_array($data[0]) && isset($data[0][0]) && is_array($data[0][0])) {
            $data = $data[0][0];
        }
        // Pokud je response array objektů, vezmi první
        else if (isset($data[0]) && is_array($data[0])) {
            $data = $data[0];
        }

        // Pokud je response objekt s head/data strukturou
        if (isset($data['head']) && is_array($data['head'])) {
            $data = $data['head'];
        }

        // Hledej hodnotu podle možných klíčů
        foreach ($possibleKeys as $key) {
            if (isset($data[$key])) {
                return (string)$data[$key];
            }
        }

        return null;
    }


    #[Route('/update-password', methods: ['POST'])]
    public function updatePassword(Request $request): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse([
                'error' => 'Nepřihlášený uživatel'
            ], Response::HTTP_UNAUTHORIZED);
        }

        $data = json_decode($request->getContent(), true);

        // Validace přítomnosti všech povinných polí
        $requiredFields = ['Stare_Heslo', 'Nove_Heslo', 'Nove_Heslo_Potvrzeni'];
        foreach ($requiredFields as $field) {
            if (!isset($data[$field]) || $data[$field] === '') {
                return new JsonResponse([
                    'error' => "Chybí parametr $field"
                ], Response::HTTP_BAD_REQUEST);
            }
        }

        // Kontrola shody nového hesla a potvrzení
        if ($data['Nove_Heslo'] !== $data['Nove_Heslo_Potvrzeni']) {
            return new JsonResponse([
                'error' => 'Hesla se neshodují'
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $intAdr = (int) $user->getIntAdr();
            $email = $user->getEmail();

            $result = $this->insyzService->updatePassword(
                $intAdr,
                $email,
                $data['Stare_Heslo'],
                $data['Nove_Heslo']
            );

            return new JsonResponse([
                'success' => true,
                'message' => 'Heslo bylo úspěšně aktualizováno',
                'result' => $result
            ]);

        } catch (Exception $e) {
            return new JsonResponse([
                'error' => $e->getMessage()
            ], Response::HTTP_BAD_REQUEST);
        }
    }

    #[Route('/system-parameters', methods: ['GET'])]
    public function getSystemParameters(Request $request): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse([
                'error' => 'Nepřihlášený uživatel'
            ], Response::HTTP_UNAUTHORIZED);
        }

        try {
            $parameters = $this->insyzService->getSystemParameters();

            return new JsonResponse($parameters);
        } catch (Exception $e) {
            return new JsonResponse(['error' => $e->getMessage()], 500);
        }
    }

}