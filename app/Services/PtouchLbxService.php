<?php

namespace App\Services;

use DOMDocument;
use DOMElement;
use Illuminate\Support\Collection;
use RuntimeException;
use ZipArchive;

/**
 * Generator file native Brother P-touch Editor 6 (.lbx & .lbxs) untuk pita TZe 12mm & 24mm (PT-P750W).
 *
 * Mengacu penuh pada skill workspace `.agents/skills/brother-ptouch-lbx-generator/SKILL.md`:
 * - Seluruh entri XML/JSON/CSV memakai UTF-8 WITHOUT BOM.
 * - Arsip `.lbxs` menggunakan struktur 3 entri di root:
 *   1. `config.json`            -> {"Version":"1.0","CurrentLbx":"<name>.lbx","CurrentCsv":"Database.csv"}
 *   2. `Database.csv`           -> headerless quoted UTF-8 CRLF (kolom posisional F1..F5)
 *   3. `ptouch-tjkt-<preset>.lbx` -> arsip .lbx dengan <database:database>, <database:dbMergeFieldStyles>,
 *                                   <database:dbTables>, objectID 5-hex unik, dan panjang >= 70.8pt (25mm).
 */
class PtouchLbxService
{
    public const NS_PT = 'http://schemas.brother.info/ptouch/2007/lbx/main';

    public const NS_STYLE = 'http://schemas.brother.info/ptouch/2007/lbx/style';

    public const NS_TEXT = 'http://schemas.brother.info/ptouch/2007/lbx/text';

    public const NS_DRAW = 'http://schemas.brother.info/ptouch/2007/lbx/draw';

    public const NS_IMAGE = 'http://schemas.brother.info/ptouch/2007/lbx/image';

    public const NS_BARCODE = 'http://schemas.brother.info/ptouch/2007/lbx/barcode';

    public const NS_DATABASE = 'http://schemas.brother.info/ptouch/2007/lbx/database';

    public const NS_TABLE = 'http://schemas.brother.info/ptouch/2007/lbx/table';

    public const NS_CABLE = 'http://schemas.brother.info/ptouch/2007/lbx/cable';

    public const NS_META = 'http://schemas.brother.info/ptouch/2007/lbx/meta';

    public const NS_DC = 'http://purl.org/dc/elements/1.1/';

    public const NS_DCTERMS = 'http://purl.org/dc/terms/';

    /**
     * Kolom database posisional pada Brother P-touch Editor 6 (F1..F5).
     *
     * F1 = QR_CODE (payload penuh), F2 = DISPLAY_CODE (pendek utk micro / penuh utk lain),
     * F3 = HEADER, F4 = NAMA_ALAT, F5 = META_INFO.
     *
     * @var list<string>
     */
    private const LBXS_FIELDS = ['F1', 'F2', 'F3', 'F4', 'F5'];

    /**
     * Batas aman panjang 1 strip pita TZe (Brother PT-P750W maks 1000mm = 2834.4pt).
     */
    private const MAX_STRIP_PT = 2690.0;

    private const MARGIN_EDGE_PT = 5.6;

    /**
     * Spesifikasi pita TZe terverifikasi untuk P-touch Editor 6 (180dpi head: 12mm=28pt, 24mm=51.2pt).
     *
     * @var array<int, array<string, string|float>>
     */
    private const TAPE_SPECS = [
        12 => [
            'width' => '33.6pt',
            'marginLeft' => '2.8pt',
            'marginRight' => '2.8pt',
            'format' => '259',
            'bgY' => 2.8,
            'bgH' => 28.0,
        ],
        24 => [
            'width' => '68pt',
            'marginLeft' => '8.4pt',
            'marginRight' => '8.4pt',
            'format' => '261',
            'bgY' => 8.4,
            'bgH' => 51.2,
        ],
    ];

    /**
     * Dimensi konten slot tiap preset thermal (dalam point, 1mm = 2.83465pt).
     * Total panjang pita = slot_w + (2 × MARGIN_EDGE_PT 5.6pt = 11.2pt):
     * - micro_12x12 : 28.0pt kotak 1:1 (pada .lbxs dipusatkan di pita min-cut 25mm = 70.8pt, HANYA 1 stiker)
     * - mini_12     : 102.2pt + 11.2pt = 113.4pt (40.0mm tepat)
     * - flag_12     : 192.9pt + 11.2pt = 204.1pt (72.0mm tepat)
     * - medium_24   : 144.7pt + 11.2pt = 155.9pt (55.0mm tepat)
     *
     * @var array<string, array{tape_mm: int, slot_w: float, gap: float}>
     */
    private const PRESET_GEOMETRY = [
        'micro_12x12' => ['tape_mm' => 12, 'slot_w' => 28.0, 'gap' => 4.0],
        'mini_12' => ['tape_mm' => 12, 'slot_w' => 102.2, 'gap' => 5.6],
        'flag_12' => ['tape_mm' => 12, 'slot_w' => 192.9, 'gap' => 5.6],
        'medium_24' => ['tape_mm' => 24, 'slot_w' => 144.7, 'gap' => 5.6],
    ];

    private int $objectSeq = 0;

    /**
     * Normalisasi preset agar selalu memakai preset pita thermal TZe (12mm/24mm).
     */
    public function resolveThermalPreset(string $preset): string
    {
        return array_key_exists($preset, self::PRESET_GEOMETRY) ? $preset : 'medium_24';
    }

    /**
     * Menghasilkan payload biner (.lbx tunggal atau .zip bila batch melebihi panjang pita 950mm).
     *
     * @param  Collection<int, array<string, mixed>>  $labels
     * @return array{binary: string, extension: string, mime: string, preset: string, parts: int}
     */
    public function buildDownloadPackage(Collection $labels, string $preset, bool $showLocation = false): array
    {
        $thermalPreset = $this->resolveThermalPreset($preset);
        $geom = self::PRESET_GEOMETRY[$thermalPreset];

        $maxPerStrip = max(
            1,
            (int) floor((self::MAX_STRIP_PT - (self::MARGIN_EDGE_PT * 2) + $geom['gap']) / ($geom['slot_w'] + $geom['gap'])),
        );

        $chunks = $labels->values()->chunk($maxPerStrip);

        if ($chunks->count() <= 1) {
            $binary = $this->buildLbxBinary($labels->values(), $thermalPreset, $showLocation);

            return [
                'binary' => $binary,
                'extension' => 'lbx',
                'mime' => 'application/octet-stream',
                'preset' => $thermalPreset,
                'parts' => 1,
            ];
        }

        $tmpZip = tempnam(sys_get_temp_dir(), 'ptouch_bundle_');
        if ($tmpZip === false) {
            throw new RuntimeException('Gagal membuat file sementara arsip P-touch.');
        }

        $zip = new ZipArchive;
        if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($tmpZip);
            throw new RuntimeException('Gagal membuka ZipArchive untuk paket P-touch.');
        }

        try {
            $partNo = 1;
            $totalParts = $chunks->count();
            foreach ($chunks as $chunk) {
                $lbxBinary = $this->buildLbxBinary($chunk->values(), $thermalPreset, $showLocation);
                $padded = str_pad((string) $partNo, 2, '0', STR_PAD_LEFT);
                $zip->addFromString("{$padded}-ptouch-tjkt-{$thermalPreset}.lbx", $lbxBinary);
                $partNo++;
            }

            $readme = "Paket Label Brother P-touch Editor 6 — INVENTARIS TJKT\r\n"
                ."Preset       : {$thermalPreset} (Pita TZe {$geom['tape_mm']}mm)\r\n"
                ."Total Label  : {$labels->count()} stiker\r\n"
                ."Jumlah File  : {$totalParts} file .lbx (dipecah otomatis karena batas maks pita PT-P750W 1000mm per cetak)\r\n\r\n"
                ."Cara Cetak:\r\n"
                ."1. Ekstrak folder ZIP ini.\r\n"
                ."2. Buka masing-masing file .lbx di Brother P-touch Editor 6 lalu cetak berurutan.\r\n";

            $zip->addFromString('CARA-CETAK.txt', $readme);
            $zip->close();

            $binary = file_get_contents($tmpZip);
            if ($binary === false) {
                throw new RuntimeException('Gagal membaca arsip ZIP paket P-touch.');
            }

            return [
                'binary' => $binary,
                'extension' => 'zip',
                'mime' => 'application/zip',
                'preset' => $thermalPreset,
                'parts' => $totalParts,
            ];
        } finally {
            @unlink($tmpZip);
        }
    }

    /**
     * Menghasilkan 1 file biner .lbx (ZIP berisi label.xml + prop.xml tanpa BOM).
     *
     * @param  Collection<int, array<string, mixed>>  $labels
     */
    public function buildLbxBinary(Collection $labels, string $preset, bool $showLocation = false): string
    {
        $thermalPreset = $this->resolveThermalPreset($preset);
        $labelXml = $this->buildLabelXml($labels, $thermalPreset, $showLocation);
        $propXml = $this->buildPropXml();

        return $this->packZipEntries([
            'label.xml' => $labelXml,
            'prop.xml' => $propXml,
        ], 'ptouch_lbx_');
    }

    /**
     * Paket ZIP siap pakai berisi 1 template stiker (.lbx), file data Excel (.xlsx), dan panduan singkat.
     *
     * @param  Collection<int, array<string, mixed>>  $labels
     * @return array{binary: string, extension: string, mime: string, preset: string}
     */
    public function buildBundleZipPackage(Collection $labels, string $preset, string $xlsxBinary, bool $showLocation = false): array
    {
        $thermalPreset = $this->resolveThermalPreset($preset);
        $geom = self::PRESET_GEOMETRY[$thermalPreset];
        $sampleLabel = $this->firstOrFallbackLabel($labels);

        $templateLbx = $this->buildLbxBinary(collect([$sampleLabel]), $thermalPreset, $showLocation);

        $mappingHint = match ($thermalPreset) {
            'micro_12x12' => 'kolom QR_CODE ke objek QR dan SHORT_CODE ke teks kode pendek',
            'medium_24' => 'kolom QR_CODE ke QR & teks kode, HEADER ke judul atas, NAMA_ALAT ke nama alat, dan META_INFO ke baris keterangan bawah',
            default => 'kolom QR_CODE ke objek QR & teks kode, HEADER ke judul atas, dan NAMA_ALAT ke nama alat',
        };

        $readme = "Paket Cetak Brother P-touch Editor 6 — INVENTARIS TJKT\r\n"
            ."Preset      : {$thermalPreset} (Pita TZe {$geom['tape_mm']}mm)\r\n"
            ."Total Data  : {$labels->count()} label\r\n\r\n"
            ."Isi Folder:\r\n"
            ."1. template-{$thermalPreset}.lbx  -> Desain 1 stiker presisi (Auto-Cut per stiker).\r\n"
            ."2. data-{$thermalPreset}.xlsx     -> Tabel Excel berisi seluruh data label.\r\n\r\n"
            ."Cara Cetak:\r\n"
            ."1. Ekstrak file ZIP ini ke satu folder.\r\n"
            ."2. Buka template-{$thermalPreset}.lbx di Brother P-touch Editor 6.\r\n"
            ."3. Klik menu Database -> Connect / Hubungkan -> pilih file data-{$thermalPreset}.xlsx di folder yang sama (centang Baris pertama berisi nama kolom / Header Row Contains Field Names).\r\n"
            ."4. Hubungkan / Merge {$mappingHint}.\r\n"
            ."5. Klik Print -> pilih Semua Data (All Records) dengan Auto-Cut / Half-Cut aktif di PT-P750W.\r\n";

        $binary = $this->packZipEntries([
            "template-{$thermalPreset}.lbx" => $templateLbx,
            "data-{$thermalPreset}.xlsx" => $xlsxBinary,
            'CARA-CETAK.txt' => $readme,
        ], 'ptouch_bundle_zip_');

        return [
            'binary' => $binary,
            'extension' => 'zip',
            'mime' => 'application/zip',
            'preset' => $thermalPreset,
        ];
    }

    /**
     * Generator native Brother P-touch Editor 6 (.lbxs — Label Set dengan Database tertanam).
     *
     * Menghasilkan arsip ZIP tepat 3 entri di root (tanpa folder pembungkus, UTF-8 tanpa BOM):
     * - config.json
     * - Database.csv (tanpa header, kolom posisional F1..F5, double-quoted, CRLF)
     * - <inner>.lbx (label.xml dengan <database:database> & binding F1..F5 + prop.xml)
     *
     * @param  Collection<int, array<string, mixed>>  $labels
     * @return array{binary: string, extension: string, mime: string, preset: string, inner_lbx: string}
     */
    public function buildLbxsPackage(Collection $labels, string $preset, bool $showLocation = false): array
    {
        $thermalPreset = $this->resolveThermalPreset($preset);
        $orderedLabels = $labels->values();
        $sampleLabel = $this->firstOrFallbackLabel($orderedLabels);
        $innerLbxName = "ptouch-tjkt-{$thermalPreset}.lbx";
        $batchMetaSample = (string) ($orderedLabels
            ->map(fn (array $label): string => $this->metaText($label, $showLocation))
            ->first(fn (string $meta): bool => $meta !== '') ?? '');
        $batchMaxCodeLen = (int) ($orderedLabels
            ->map(fn (array $label): int => strlen($this->cleanText((string) ($label['code'] ?? ''))))
            ->max() ?? strlen($this->cleanText((string) ($sampleLabel['code'] ?? ''))));

        $labelXml = $this->buildLbxsLabelXml($sampleLabel, $thermalPreset, $showLocation, $batchMetaSample, $batchMaxCodeLen);
        $propXml = $this->buildPropXml();
        $innerLbxBinary = $this->packZipEntries([
            'label.xml' => $labelXml,
            'prop.xml' => $propXml,
        ], 'ptouch_inner_lbx_');

        $csvData = $this->buildEmbeddedCsv($orderedLabels, $showLocation, $thermalPreset);
        $configJson = json_encode([
            'Version' => '1.0',
            'CurrentLbx' => $innerLbxName,
            'CurrentCsv' => 'Database.csv',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($configJson === false) {
            throw new RuntimeException('Gagal menyusun config.json untuk .lbxs.');
        }

        $binary = $this->packZipEntries([
            'config.json' => $configJson,
            'Database.csv' => $csvData,
            $innerLbxName => $innerLbxBinary,
        ], 'ptouch_lbxs_');

        return [
            'binary' => $binary,
            'extension' => 'lbxs',
            'mime' => 'application/octet-stream',
            'preset' => $thermalPreset,
            'inner_lbx' => $innerLbxName,
        ];
    }

    /**
     * Membangun isi XML label.xml untuk file .lbx berdiri sendiri (strip multi-label).
     *
     * @param  Collection<int, array<string, mixed>>  $labels
     */
    public function buildLabelXml(Collection $labels, string $preset, bool $showLocation = false): string
    {
        $this->objectSeq = 0;

        $thermalPreset = $this->resolveThermalPreset($preset);
        $geom = self::PRESET_GEOMETRY[$thermalPreset];
        $tape = self::TAPE_SPECS[$geom['tape_mm']];

        $count = max(1, $labels->count());
        $contentWidthPt = ($count * $geom['slot_w']) + (max(0, $count - 1) * $geom['gap']);
        $totalHeightPt = round((self::MARGIN_EDGE_PT * 2) + $contentWidthPt, 1);

        $firstLabel = $this->firstOrFallbackLabel($labels);
        $paperColor = $this->resolvePaperColor($thermalPreset, $firstLabel);

        [$doc, , $objects] = $this->createBaseLabelDocument($tape, $contentWidthPt, $totalHeightPt, $paperColor);

        foreach ($labels->values() as $index => $label) {
            $slotX = self::MARGIN_EDGE_PT + ($index * ($geom['slot_w'] + $geom['gap']));

            match ($thermalPreset) {
                'micro_12x12' => $this->appendMicroSticker($doc, $objects, $label, $slotX, (float) $tape['bgY'], (float) $tape['bgH']),
                'mini_12' => $this->appendMiniSticker($doc, $objects, $label, $slotX, (float) $tape['bgY'], (float) $tape['bgH']),
                'flag_12' => $this->appendFlagSticker($doc, $objects, $label, $slotX, (float) $tape['bgY'], (float) $tape['bgH']),
                default => $this->appendMedium24Sticker($doc, $objects, $label, $slotX, (float) $tape['bgY'], (float) $tape['bgH'], $showLocation),
            };
        }

        return $this->serializeXml($doc, 'Gagal men-serialisasi label.xml.');
    }

    /**
     * Membangun label.xml untuk template tunggal (.lbxs) sesuai schema P-touch Editor 6 + PT-P750W.
     *
     * Untuk preset sub-25mm (`micro_12x12`), panjang pita tetap 70.8pt (25.0mm min auto-cut PT-P750W)
     * namun HANYA 1 stiker kotak 12×12mm (28×28pt) yang dicetak di tengah agar hasil cetak tidak ganda.
     *
     * @param  array<string, mixed>  $sampleLabel
     */
    public function buildLbxsLabelXml(
        array $sampleLabel,
        string $preset,
        bool $showLocation = false,
        ?string $batchMetaSample = null,
        ?int $batchMaxCodeLen = null,
    ): string {
        $this->objectSeq = 0;

        $thermalPreset = $this->resolveThermalPreset($preset);
        $geom = self::PRESET_GEOMETRY[$thermalPreset];
        $tape = self::TAPE_SPECS[$geom['tape_mm']];

        // XXS micro_12x12 memakai panjang pita 14.0mm (39.7pt = 28.5pt konten + 11.2pt margin 2mm kiri/kanan)
        $contentWidthPt = $thermalPreset === 'micro_12x12' ? 28.5 : $geom['slot_w'];
        $totalHeightPt = round((self::MARGIN_EDGE_PT * 2) + $contentWidthPt, 1);
        $paperColor = $this->resolvePaperColor($thermalPreset, $sampleLabel);
        $resolvedMetaSample = $batchMetaSample ?? $this->metaText($sampleLabel, $showLocation);
        $maxCodeLen = max(
            strlen($this->cleanText((string) ($sampleLabel['code'] ?? ''))),
            (int) ($batchMaxCodeLen ?? 0),
        );

        [$doc, $root, $objects] = $this->createBaseLabelDocument($tape, $contentWidthPt, $totalHeightPt, $paperColor);

        $slotX = self::MARGIN_EDGE_PT;

        if ($thermalPreset === 'micro_12x12') {
            $centeredX = round($slotX + (($contentWidthPt - $geom['slot_w']) / 2), 1);
            $this->appendMicroSticker($doc, $objects, $sampleLabel, $centeredX, (float) $tape['bgY'], (float) $tape['bgH'], true, $maxCodeLen);
        } else {
            match ($thermalPreset) {
                'mini_12' => $this->appendMiniSticker($doc, $objects, $sampleLabel, $slotX, (float) $tape['bgY'], (float) $tape['bgH'], true, $maxCodeLen),
                'flag_12' => $this->appendFlagSticker($doc, $objects, $sampleLabel, $slotX, (float) $tape['bgY'], (float) $tape['bgH'], true, $maxCodeLen),
                default => $this->appendMedium24Sticker($doc, $objects, $sampleLabel, $slotX, (float) $tape['bgY'], (float) $tape['bgH'], $showLocation, true, $resolvedMetaSample, $maxCodeLen),
            };
        }

        $this->appendDatabaseSection($doc, $root);

        return $this->serializeXml($doc, 'Gagal men-serialisasi label.xml (.lbxs).');
    }

    /**
     * Membangun Database.csv tanpa header, double-quoted, UTF-8 tanpa BOM, dan CRLF (`\r\n`).
     *
     * Kolom posisional:
     * - F1: QR_CODE (kode QR penuh)
     * - F2: DISPLAY_CODE (kode pendek untuk Micro 12x12mm atau kode penuh untuk preset lain)
     * - F3: HEADER (INVENTARIS TJKT / INVENTARIS TJKT * / KIT CUSTOM TJKT)
     * - F4: NAMA_ALAT
     * - F5: META_INFO (lokasi/rak hanya saat Tampilkan Lokasi aktif — identik dengan preview web)
     *
     * @param  Collection<int, array<string, mixed>>  $labels
     */
    public function buildEmbeddedCsv(Collection $labels, bool $showLocation = false, string $preset = 'medium_24'): string
    {
        $lines = [];
        $thermalPreset = $this->resolveThermalPreset($preset);
        $useShortDisplay = $thermalPreset === 'micro_12x12';

        foreach ($labels as $label) {
            $code = $this->cleanText((string) ($label['code'] ?? ''));
            $shortCode = preg_replace('/^TJKT-/', '', $code) ?: $code;
            $displayCode = $useShortDisplay ? $shortCode : $code;
            $header = $this->cleanText($this->headerText($label, $thermalPreset));
            $name = $this->cleanText((string) ($label['name'] ?? ''));
            $meta = $this->cleanText($this->metaText($label, $showLocation));

            $row = [$code, $displayCode, $header, $name, $meta];
            $quoted = array_map(
                fn (string $cell): string => '"'.str_replace('"', '""', mb_substr($cell, 0, 255, 'UTF-8')).'"',
                $row,
            );
            $lines[] = implode(',', $quoted);
        }

        return implode("\r\n", $lines)."\r\n";
    }

    /**
     * Membangun prop.xml sesuai standar Brother P-touch Editor (UTF-8 tanpa BOM).
     */
    public function buildPropXml(): string
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = false;

        $root = $doc->createElementNS(self::NS_META, 'meta:properties');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:dc', self::NS_DC);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:dcterms', self::NS_DCTERMS);
        $doc->appendChild($root);

        $nowUtc = now('UTC')->format('Y-m-d\TH:i:s\Z');

        $fields = [
            [self::NS_META, 'meta:appName', 'P-touch Editor'],
            [self::NS_DC, 'dc:title', 'INVENTARIS TJKT'],
            [self::NS_DC, 'dc:subject', ''],
            [self::NS_DC, 'dc:creator', 'LATEKAJE v4'],
            [self::NS_META, 'meta:keyword', ''],
            [self::NS_DC, 'dc:description', 'Label QR Inventaris TJKT SMK Walisongo Pecangaan'],
            [self::NS_META, 'meta:template', ''],
            [self::NS_DCTERMS, 'dcterms:created', $nowUtc],
            [self::NS_DCTERMS, 'dcterms:modified', $nowUtc],
            [self::NS_META, 'meta:lastPrinted', ''],
            [self::NS_META, 'meta:modifiedBy', 'LATEKAJE v4'],
            [self::NS_META, 'meta:revision', '1'],
            [self::NS_META, 'meta:editTime', '0'],
            [self::NS_META, 'meta:numPages', '1'],
            [self::NS_META, 'meta:numWords', '0'],
            [self::NS_META, 'meta:numChars', '0'],
            [self::NS_META, 'meta:security', '0'],
            [self::NS_META, 'meta:transferScript', ''],
        ];

        foreach ($fields as [$ns, $tag, $value]) {
            $el = $doc->createElementNS($ns, $tag);
            if ($value !== '') {
                $el->appendChild($doc->createTextNode($value));
            }
            $root->appendChild($el);
        }

        return $this->serializeXml($doc, 'Gagal men-serialisasi prop.xml.');
    }

    /**
     * Inisialisasi kerangka XML label.xml (root, body, sheet, paper, cutLine, background, objects).
     *
     * @param  array<string, string|float>  $tape
     * @return array{0: DOMDocument, 1: DOMElement, 2: DOMElement}
     */
    private function createBaseLabelDocument(
        array $tape,
        float $contentWidthPt,
        float $totalHeightPt,
        string $paperColor = '#FFFFFF',
    ): array {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = false;

        $root = $doc->createElementNS(self::NS_PT, 'pt:document');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:style', self::NS_STYLE);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:text', self::NS_TEXT);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:draw', self::NS_DRAW);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:image', self::NS_IMAGE);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:barcode', self::NS_BARCODE);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:database', self::NS_DATABASE);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:table', self::NS_TABLE);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cable', self::NS_CABLE);
        $root->setAttribute('version', '1.11');
        $root->setAttribute('generator', 'P-touch Editor 6.13.0.0 Windows');
        $doc->appendChild($root);

        $body = $doc->createElementNS(self::NS_PT, 'pt:body');
        $body->setAttribute('currentSheet', '1');
        $body->setAttribute('direction', 'LTR');
        $root->appendChild($body);

        $sheet = $doc->createElementNS(self::NS_STYLE, 'style:sheet');
        $sheet->setAttribute('name', '1');
        $body->appendChild($sheet);

        $paper = $doc->createElementNS(self::NS_STYLE, 'style:paper');
        $paper->setAttribute('media', '0');
        $paper->setAttribute('width', (string) $tape['width']);
        $paper->setAttribute('height', $this->pt($totalHeightPt));
        $paper->setAttribute('marginLeft', (string) $tape['marginLeft']);
        $paper->setAttribute('marginTop', $this->pt(self::MARGIN_EDGE_PT));
        $paper->setAttribute('marginRight', (string) $tape['marginRight']);
        $paper->setAttribute('marginBottom', $this->pt(self::MARGIN_EDGE_PT));
        $paper->setAttribute('orientation', 'landscape');
        $paper->setAttribute('autoLength', 'false');
        $paper->setAttribute('monochromeDisplay', 'true');
        $paper->setAttribute('printColorDisplay', 'false');
        $paper->setAttribute('printColorsID', '0');
        $paper->setAttribute('paperColor', $paperColor);
        $paper->setAttribute('paperInk', '#000000');
        $paper->setAttribute('split', '1');
        $paper->setAttribute('format', (string) $tape['format']);
        $paper->setAttribute('backgroundTheme', '0');
        $paper->setAttribute('printerID', '26672');
        $paper->setAttribute('printerName', 'Brother PT-P750W');
        $sheet->appendChild($paper);

        $cutLine = $doc->createElementNS(self::NS_STYLE, 'style:cutLine');
        $cutLine->setAttribute('regularCut', '0pt');
        $cutLine->setAttribute('freeCut', '');
        $sheet->appendChild($cutLine);

        $bg = $doc->createElementNS(self::NS_STYLE, 'style:backGround');
        $bg->setAttribute('x', $this->pt(self::MARGIN_EDGE_PT));
        $bg->setAttribute('y', $this->pt((float) $tape['bgY']));
        $bg->setAttribute('width', $this->pt($contentWidthPt));
        $bg->setAttribute('height', $this->pt((float) $tape['bgH']));
        $bg->setAttribute('brushStyle', 'NULL');
        $bg->setAttribute('brushId', '0');
        $bg->setAttribute('userPattern', 'NONE');
        $bg->setAttribute('userPatternId', '0');
        $bg->setAttribute('color', '#000000');
        $bg->setAttribute('printColorNumber', '1');
        $bg->setAttribute('backColor', '#FFFFFF');
        $bg->setAttribute('backPrintColorNumber', '0');
        $sheet->appendChild($bg);

        $objects = $doc->createElementNS(self::NS_PT, 'pt:objects');
        $sheet->appendChild($objects);

        return [$doc, $root, $objects];
    }

    /**
     * Menyisipkan <database:database> resmi P-touch Editor 6 (Database.csv headerless F1..F5).
     */
    private function appendDatabaseSection(DOMDocument $doc, DOMElement $root): void
    {
        $database = $doc->createElementNS(self::NS_DATABASE, 'database:database');
        $database->setAttribute('type', 'FILE');
        $database->setAttribute('databasePath', 'Database.csv');
        $database->setAttribute('mergeTable', 'Database.csv');
        $database->setAttribute('mergeTableType', 'TABLE');
        $database->setAttribute('currentRecord', '1');
        $database->setAttribute('containsFieldName', 'false');
        $database->setAttribute('readonly', 'true');
        $database->setAttribute('cellWidths', '0');

        $stylesEl = $doc->createElementNS(self::NS_DATABASE, 'database:dbMergeFieldStyles');
        foreach (self::LBXS_FIELDS as $field) {
            $styleEl = $doc->createElementNS(self::NS_DATABASE, 'database:dbMergeFieldStyle');
            $styleEl->setAttribute('name', $field);
            $styleEl->setAttribute('fieldName', $field);
            $styleEl->setAttribute('joinedField', 'false');
            $stylesEl->appendChild($styleEl);
        }
        $database->appendChild($stylesEl);

        $tablesEl = $doc->createElementNS(self::NS_DATABASE, 'database:dbTables');
        $tableEl = $doc->createElementNS(self::NS_DATABASE, 'database:dbTable');
        $tableEl->setAttribute('name', 'Database.csv');
        foreach (self::LBXS_FIELDS as $field) {
            $fieldEl = $doc->createElementNS(self::NS_DATABASE, 'database:dbField');
            $fieldEl->setAttribute('fieldName', $field);
            $fieldEl->setAttribute('joinedField', 'false');
            $fieldEl->setAttribute('removeEmptyLine', 'false');
            $tableEl->appendChild($fieldEl);
        }
        $tablesEl->appendChild($tableEl);
        $database->appendChild($tablesEl);

        $root->appendChild($database);
    }

    /**
     * Preset 1: XXS Micro 12x12mm (Pita TZe 12mm Putih) — HANYA 1 stiker kotak 1:1 (tanpa ganda).
     *
     * @param  array<string, mixed>  $label
     */
    private function appendMicroSticker(
        DOMDocument $doc,
        DOMElement $objects,
        array $label,
        float $slotX,
        float $topY,
        float $height,
        bool $bindDatabase = false,
        ?int $maxCodeLen = null,
    ): void {
        $slotW = self::PRESET_GEOMETRY['micro_12x12']['slot_w'];
        $code = $this->cleanText((string) ($label['code'] ?? ''));
        $shortCode = preg_replace('/^TJKT-/', '', $code) ?: $code;
        $qrMetrics = $this->resolveQrMetrics(max(strlen($code), (int) ($maxCodeLen ?? 0)), 20.5);
        $qrSize = $qrMetrics['size'];

        $qrOffsetX = round(($slotW - $qrSize) / 2, 1);
        $qrOffsetY = $qrSize <= 20.5 ? 0.8 : 0.4;
        $this->addQrBarcode(
            $doc,
            $objects,
            $slotX + $qrOffsetX,
            $topY + $qrOffsetY,
            $qrSize,
            $code,
            $this->cellPt($qrMetrics['cell']),
            false,
            $bindDatabase ? 'F1' : null,
        );

        // Bingkai luar digambar sesudah QR agar quiet-zone putih tidak memutus garis bingkai
        $this->addRect($doc, $objects, $slotX, $topY, $slotW, $height, 0.5, false);

        $textOffsetY = $qrSize <= 20.5 ? 21.4 : 23.4;
        $textHeight = $qrSize <= 20.5 ? 5.8 : 4.2;

        $this->addText(
            $doc,
            $objects,
            $slotX + 0.8,
            $topY + $textOffsetY,
            $slotW - 1.6,
            $textHeight,
            $shortCode,
            fontName: 'Consolas',
            fontSizePt: 4.2,
            weight: 700,
            align: 'CENTER',
            dbField: $bindDatabase ? 'F2' : null,
        );
    }

    /**
     * Preset 2: XS Mini 40x12mm (Pita TZe 12mm Putih) — tepat 40.0mm, cellSize 1.2pt (3 dot 180 DPI -> tinta QR 25.2pt = 8.9mm), identik web.
     *
     * @param  array<string, mixed>  $label
     */
    private function appendMiniSticker(
        DOMDocument $doc,
        DOMElement $objects,
        array $label,
        float $slotX,
        float $topY,
        float $height,
        bool $bindDatabase = false,
        ?int $maxCodeLen = null,
    ): void {
        $slotW = self::PRESET_GEOMETRY['mini_12']['slot_w'];
        $code = $this->cleanText((string) ($label['code'] ?? ''));
        $name = $this->cleanText((string) ($label['name'] ?? ''));
        $header = $this->headerText($label, 'mini_12');

        // Untuk kode V1 (<=14 char), cellSize 1.2pt menghasilkan tinta QR 25.2pt (8.9mm) yang pas di dalam tinggi cetak 28.0pt (9.9mm);
        // quiet-zone putih 2.4pt/sisi membuat kotak total 30.0pt dipusatkan di y=1.8pt (tinta hitam 4.2..29.4pt tetap di dalam bingkai 2.8..30.8pt).
        $qrMetrics = $this->resolveQrMetrics(max(strlen($code), (int) ($maxCodeLen ?? 0)), 26.0, maxBoxPt: 30.0);
        $qrSize = $qrMetrics['size'];
        $qrX = $qrSize > 25.0 ? $slotX : ($slotX + ($qrSize <= 20.5 ? 2.4 : 1.4));
        $qrY = round($topY + (($height - $qrSize) / 2), 1);

        $textOffset = $qrSize > 25.0 ? 30.4 : 25.4;
        $textX = $slotX + $textOffset;
        $textW = $slotW - $textOffset - 2.0;

        // Gambar QR lebih dulu lalu bingkai luar (brushStyle=NULL) di atasnya agar quiet-zone putih tidak memutus garis bingkai
        $this->addQrBarcode(
            $doc,
            $objects,
            $qrX,
            $qrY,
            $qrSize,
            $code,
            $this->cellPt($qrMetrics['cell']),
            false,
            $bindDatabase ? 'F1' : null,
        );

        $this->addRect($doc, $objects, $slotX, $topY, $slotW, $height, 0.6, false);
        $this->addRect($doc, $objects, $textX, $topY + 8.2, $textW, 0.5, 0.2, true);

        $this->addText($doc, $objects, $textX, $topY + 1.6, $textW, 6.0, $header, 'Segoe UI Black', 4.5, 900, 'LEFT', dbField: $bindDatabase ? 'F3' : null);
        $this->addText($doc, $objects, $textX, $topY + 9.4, $textW, 8.6, $code, 'Consolas', 6.4, 400, 'LEFT', dbField: $bindDatabase ? 'F2' : null);
        $this->addText($doc, $objects, $textX, $topY + 18.4, $textW, 7.8, $name, 'Segoe UI', 5.0, 700, 'LEFT', dbField: $bindDatabase ? 'F4' : null);
    }

    /**
     * Preset 3: CF Cable Flag 72x12mm (Pita TZe 12mm Kuning) — tepat 72.0mm, cellSize 1.2pt (tinta QR 8.9mm), sayap kanan cermin + garis putus-putus lipat.
     *
     * @param  array<string, mixed>  $label
     */
    private function appendFlagSticker(
        DOMDocument $doc,
        DOMElement $objects,
        array $label,
        float $slotX,
        float $topY,
        float $height,
        bool $bindDatabase = false,
        ?int $maxCodeLen = null,
    ): void {
        $slotW = self::PRESET_GEOMETRY['flag_12']['slot_w'];
        $wingW = 76.5; // 27.0mm tepat seperti preview web
        $foldW = round($slotW - ($wingW * 2), 1); // 39.9pt (~14.1mm)

        $code = $this->cleanText((string) ($label['code'] ?? ''));
        $name = $this->cleanText((string) ($label['name'] ?? ''));
        $header = $this->headerText($label, 'flag_12');
        $effectiveCodeLen = max(strlen($code), (int) ($maxCodeLen ?? 0));

        $foldX = $slotX + $wingW;

        // Sayap kiri: [QR] [Teks rata kiri]
        $this->appendFlagWing($doc, $objects, $slotX, $topY, $wingW, $height, $code, $name, $header, $effectiveCodeLen, $bindDatabase, mirrored: false);

        // Sayap kanan (cermin identik web): [Teks rata kanan] [QR]
        $this->appendFlagWing($doc, $objects, $foldX + $foldW, $topY, $wingW, $height, $code, $name, $header, $effectiveCodeLen, $bindDatabase, mirrored: true);

        // Bingkai luar & 2 garis vertikal putus-putus zona lipat digambar di atas QR agar tetap utuh
        $this->addRect($doc, $objects, $slotX, $topY, $slotW, $height, 0.6, false);
        foreach ([$foldX, $foldX + $foldW - 0.5] as $dashX) {
            foreach ([1.6, 8.4, 15.2, 22.0] as $dashOffsetY) {
                $this->addRect($doc, $objects, $dashX, $topY + $dashOffsetY, 0.5, 4.4, 0.2, true);
            }
        }

        // Zona lipat tengah — teks statis identik web ("LIPAT KABEL")
        $this->addText($doc, $objects, $foldX + 1.5, $topY + 8.5, $foldW - 3.0, 11.0, 'LIPAT KABEL', 'Segoe UI', 4.5, 700, 'CENTER');
    }

    private function appendFlagWing(
        DOMDocument $doc,
        DOMElement $objects,
        float $wingX,
        float $topY,
        float $wingW,
        float $height,
        string $code,
        string $name,
        string $header,
        int $effectiveCodeLen,
        bool $bindDatabase = false,
        bool $mirrored = false,
    ): void {
        $qrMetrics = $this->resolveQrMetrics($effectiveCodeLen, 26.0, maxBoxPt: 30.0);
        $qrSize = $qrMetrics['size'];
        $qrPad = $qrSize > 25.0 ? 0.0 : ($qrSize <= 20.5 ? 1.8 : 1.2);
        $textGap = $qrSize > 25.0 ? 0.4 : 1.8;
        $qrY = round($topY + (($height - $qrSize) / 2), 1);

        $qrX = $mirrored ? ($wingX + $wingW - $qrSize - $qrPad) : ($wingX + $qrPad);
        $textX = $mirrored ? ($wingX + 1.4) : ($wingX + $qrPad + $qrSize + $textGap);
        $textW = $wingW - ($qrPad + $qrSize + $textGap) - 1.4;
        $align = $mirrored ? 'RIGHT' : 'LEFT';

        $this->addQrBarcode(
            $doc,
            $objects,
            $qrX,
            $qrY,
            $qrSize,
            $code,
            $this->cellPt($qrMetrics['cell']),
            false,
            $bindDatabase ? 'F1' : null,
        );

        $this->addText($doc, $objects, $textX, $topY + 1.8, $textW, 6.0, $header, 'Segoe UI Black', 4.0, 900, $align, dbField: $bindDatabase ? 'F3' : null);
        $this->addText($doc, $objects, $textX, $topY + 9.0, $textW, 8.6, $code, 'Consolas', 5.4, 400, $align, dbField: $bindDatabase ? 'F2' : null);
        $this->addText($doc, $objects, $textX, $topY + 18.2, $textW, 7.8, $name, 'Segoe UI', 4.4, 700, $align, dbField: $bindDatabase ? 'F4' : null);
    }

    /**
     * Preset 4: M Sedang 55x24mm (Pita TZe 24mm Putih / Kuning) — tepat 55.0mm,
     * QR besar penuh bingkai (cellSize 1.6pt maks 180 DPI PT-P750W + Version 3 -> tinta QR 46.4pt = 16.4mm,
     * terpusat sempurna dengan margin 0.85mm atas/bawah), bobot huruf & mode 3/4 baris identik preview web.
     *
     * @param  array<string, mixed>  $label
     */
    private function appendMedium24Sticker(
        DOMDocument $doc,
        DOMElement $objects,
        array $label,
        float $slotX,
        float $topY,
        float $height,
        bool $showLocation,
        bool $bindDatabase = false,
        string $metaFallback = '',
        ?int $maxCodeLen = null,
    ): void {
        $slotW = self::PRESET_GEOMETRY['medium_24']['slot_w'];
        $code = $this->cleanText((string) ($label['code'] ?? ''));
        $name = $this->cleanText((string) ($label['name'] ?? ''));
        $header = $this->headerText($label, 'medium_24');
        $metaLine = $this->metaText($label, $showLocation);
        $renderMeta = $metaLine !== '' || ($bindDatabase && $metaFallback !== '');
        $displayMeta = $metaLine !== '' ? $metaLine : $metaFallback;

        // PT-P750W (180 DPI) membatasi cellSize QR native maks 1.6pt (4 dot).
        // Dengan version="3" (29x29, kapasitas <=42 byte @ ECC 15%) pada 1.6pt:
        // tinta hitam QR tepat 46.4pt (16.4mm) memenuhi tinggi cetak 51.2pt (18.1mm) secara simetris (margin 2.4pt atas/bawah),
        // dengan kotak total 52.8pt (quiet-zone putih 0.8pt di luar tepi bingkai, bingkai digambar di atasnya).
        $effectiveCodeLen = max(strlen($code), (int) ($maxCodeLen ?? 0));
        if ($effectiveCodeLen <= 40) {
            $qrCell = 1.6;
            $qrSize = 52.8; // (29 + 4) * 1.6pt
            $qrVersion = '3';
            $qrX = $slotX;
            $textOffset = 53.0;
        } else {
            $qrCell = 1.2;
            $qrSize = 44.4; // (33 + 4) * 1.2pt (V4)
            $qrVersion = 'auto';
            $qrX = $slotX + 2.4;
            $textOffset = 49.0;
        }
        $qrY = round($topY + (($height - $qrSize) / 2), 1);

        $textX = $slotX + $textOffset;
        $textW = $slotW - $textOffset - 3.0;

        // Gambar QR lebih dulu lalu bingkai luar (brushStyle=NULL) di atasnya agar bingkai tetap utuh tajam
        $this->addQrBarcode(
            $doc,
            $objects,
            $qrX,
            $qrY,
            $qrSize,
            $code,
            $this->cellPt($qrCell),
            false,
            $bindDatabase ? 'F1' : null,
            $qrVersion,
        );

        $this->addRect($doc, $objects, $slotX, $topY, $slotW, $height, 0.7, false);
        $underlineY = $renderMeta ? ($topY + 11.0) : ($topY + 15.2);
        $this->addRect($doc, $objects, $textX, $underlineY, $textW, 0.7, 0.2, true);

        if ($renderMeta) {
            // Mode 4 baris (hanya saat Tampilkan Lokasi di Stiker aktif)
            $this->addText($doc, $objects, $textX, $topY + 2.8, $textW, 7.4, $header, 'Segoe UI Black', 5.8, 900, 'LEFT', dbField: $bindDatabase ? 'F3' : null);
            $this->addText($doc, $objects, $textX, $topY + 12.6, $textW, 9.8, $code, 'Consolas', 8.2, 400, 'LEFT', dbField: $bindDatabase ? 'F2' : null);
            $this->addText($doc, $objects, $textX, $topY + 23.0, $textW, 16.4, $name, 'Segoe UI', 6.2, 700, 'LEFT', autoLf: true, dbField: $bindDatabase ? 'F4' : null, vAlign: 'TOP');
            $this->addText($doc, $objects, $textX, $topY + 40.2, $textW, 8.2, $displayMeta, 'Segoe UI', 5.2, 400, 'LEFT', dbField: $bindDatabase ? 'F5' : null);
        } else {
            // Mode 3 baris bersih identik preview web (terpusat vertikal sejajar QR)
            $this->addText($doc, $objects, $textX, $topY + 6.0, $textW, 8.4, $header, 'Segoe UI Black', 6.2, 900, 'LEFT', dbField: $bindDatabase ? 'F3' : null);
            $this->addText($doc, $objects, $textX, $topY + 17.0, $textW, 10.6, $code, 'Consolas', 8.5, 400, 'LEFT', dbField: $bindDatabase ? 'F2' : null);
            $this->addText($doc, $objects, $textX, $topY + 28.6, $textW, 18.0, $name, 'Segoe UI', 6.6, 700, 'LEFT', autoLf: true, dbField: $bindDatabase ? 'F4' : null, vAlign: 'TOP');
        }
    }

    private function addRect(
        DOMDocument $doc,
        DOMElement $objects,
        float $x,
        float $y,
        float $w,
        float $h,
        float $strokePt,
        bool $filled,
    ): void {
        $rect = $doc->createElementNS(self::NS_DRAW, 'draw:rect');
        $objStyle = $this->createObjectStyle(
            $doc,
            $x,
            $y,
            $w,
            $h,
            penStyle: $filled ? 'NULL' : 'INSIDEFRAME',
            penWidthPt: $strokePt,
            brushStyle: $filled ? 'PATTERN' : 'NULL',
            objectName: 'Shape'.(++$this->objectSeq),
        );
        $rect->appendChild($objStyle);

        $rectStyle = $doc->createElementNS(self::NS_DRAW, 'draw:rectStyle');
        $rectStyle->setAttribute('shape', 'RECTANGLE');
        $rectStyle->setAttribute('roundnessX', '0pt');
        $rectStyle->setAttribute('roundnessY', '0pt');
        $rect->appendChild($rectStyle);

        $objects->appendChild($rect);
    }

    private function addQrBarcode(
        DOMDocument $doc,
        DOMElement $objects,
        float $x,
        float $y,
        float $sizePt,
        string $payload,
        string $cellSizePt,
        bool $margin,
        ?string $dbField = null,
        string $qrVersion = 'auto',
    ): void {
        if ($payload === '') {
            return;
        }

        $seq = ++$this->objectSeq;
        $objectName = 'QR'.$seq;

        $barcode = $doc->createElementNS(self::NS_BARCODE, 'barcode:barcode');
        $objStyle = $this->createObjectStyle(
            $doc,
            $x,
            $y,
            $sizePt,
            $sizePt,
            penStyle: 'NULL',
            penWidthPt: 0.5,
            brushStyle: 'NULL',
            objectName: $objectName,
            objectSeq: $seq,
            dbField: $dbField,
        );
        $barcode->appendChild($objStyle);

        $barcodeStyle = $doc->createElementNS(self::NS_BARCODE, 'barcode:barcodeStyle');
        $barcodeStyle->setAttribute('protocol', 'QRCODE');
        $barcodeStyle->setAttribute('lengths', '48');
        $barcodeStyle->setAttribute('zeroFill', 'false');
        $barcodeStyle->setAttribute('barWidth', $cellSizePt);
        $barcodeStyle->setAttribute('barRatio', '1:3');
        $barcodeStyle->setAttribute('humanReadable', 'false');
        $barcodeStyle->setAttribute('humanReadableAlignment', 'CENTER');
        $barcodeStyle->setAttribute('checkDigit', 'false');
        $barcodeStyle->setAttribute('autoLengths', 'true');
        $barcodeStyle->setAttribute('margin', $margin ? 'true' : 'false');
        $barcodeStyle->setAttribute('sameLengthBar', 'false');
        $barcodeStyle->setAttribute('bearerBar', 'false');
        $barcode->appendChild($barcodeStyle);

        $qrStyle = $doc->createElementNS(self::NS_BARCODE, 'barcode:qrcodeStyle');
        $qrStyle->setAttribute('model', '2');
        $qrStyle->setAttribute('eccLevel', '15%');
        $qrStyle->setAttribute('cellSize', $cellSizePt);
        $qrStyle->setAttribute('mbcs', 'auto');
        $qrStyle->setAttribute('joint', '1');
        $qrStyle->setAttribute('version', $qrVersion);
        if ($qrVersion !== 'auto') {
            $qrStyle->setAttribute('changeVersionDrag', 'false');
        }
        $barcode->appendChild($qrStyle);

        $data = $doc->createElementNS(self::NS_PT, 'pt:data');
        $data->appendChild($doc->createTextNode($payload));
        $barcode->appendChild($data);

        $objects->appendChild($barcode);
    }

    /**
     * Hitung ukuran sel QR (`cellSize`) & kotak aktual pada grid thermal 180 DPI Brother PT-P750W.
     *
     * ATURAN KRITIS PT-P750W (180 DPI -> 1 dot = 0.4pt):
     * Brother P-touch Editor 6 HANYA menerima `cellSize` kelipatan tepat 0.4pt hingga maks `1.6pt` (`0.8pt`, `1.2pt`, `1.6pt`).
     * Nilai di atas `1.6pt` (mis. `2.0pt`) di-clamp ke `1.6pt`, sedangkan nilai di luar grid (mis. `1pt` / `1.9pt`)
     * direset otomatis ke default `1.2pt` Version 2.
     * Quiet-zone putih Brother selalu +4 modul (`2 × cellSize` per sisi), sehingga:
     * - `inkSize  = inkModules × cell` (tinta hitam aktual yang WAJIB muat dalam tinggi cetak bingkai)
     * - `boxSize  = (inkModules + 4) × cell` (kotak total termasuk quiet-zone putih)
     *
     * @return array{cell: float, size: float, ink: float}
     */
    private function resolveQrMetrics(int $payloadLen, float $maxInkPt, ?float $maxBoxPt = null): array
    {
        $inkModules = match (true) {
            $payloadLen <= 14 => 21, // QR Version 1 (21x21)
            $payloadLen <= 26 => 25, // QR Version 2 (25x25)
            default => 29,           // QR Version 3 (29x29)
        };
        $boxModules = $inkModules + 4; // +2 modul quiet-zone putih per sisi
        $boxCap = $maxBoxPt ?? $maxInkPt;

        foreach ([1.6, 1.2, 0.8] as $cell) {
            $ink = round($inkModules * $cell, 1);
            $size = round($boxModules * $cell, 1);
            if ($ink <= $maxInkPt && $size <= $boxCap) {
                return ['cell' => $cell, 'size' => $size, 'ink' => $ink];
            }
        }

        return [
            'cell' => 0.8,
            'size' => round($boxModules * 0.8, 1),
            'ink' => round($inkModules * 0.8, 1),
        ];
    }

    /**
     * Format cellSize/barWidth selalu 1 angka desimal (cth: `0.8pt`, `1.2pt`, `1.6pt`, `2.0pt`) sesuai standar .lbx Brother.
     */
    private function cellPt(float $value): string
    {
        return number_format($value, 1, '.', '').'pt';
    }

    private function addText(
        DOMDocument $doc,
        DOMElement $objects,
        float $x,
        float $y,
        float $w,
        float $h,
        string $content,
        string $fontName,
        float $fontSizePt,
        int $weight,
        string $align,
        bool $autoLf = false,
        ?string $dbField = null,
        bool $inverted = false,
        string $vAlign = 'CENTER',
    ): void {
        $text = $this->cleanText($content);
        if ($text === '') {
            return;
        }

        $seq = ++$this->objectSeq;
        $objectName = 'Text'.$seq;

        $textEl = $doc->createElementNS(self::NS_TEXT, 'text:text');
        $objStyle = $this->createObjectStyle(
            $doc,
            $x,
            $y,
            $w,
            $h,
            penStyle: 'NULL',
            penWidthPt: 0.5,
            brushStyle: 'NULL',
            objectName: $objectName,
            objectSeq: $seq,
            dbField: $dbField,
        );
        $textEl->appendChild($objStyle);

        $textEl->appendChild($this->createFontInfo($doc, $fontName, $fontSizePt, $weight, $inverted));

        $textControl = $doc->createElementNS(self::NS_TEXT, 'text:textControl');
        $textControl->setAttribute('control', 'FIXEDFRAME');
        $textControl->setAttribute('clipFrame', 'false');
        $textControl->setAttribute('aspectNormal', 'true');
        $textControl->setAttribute('shrink', 'true');
        $textControl->setAttribute('autoLF', $autoLf ? 'true' : 'false');
        $textControl->setAttribute('avoidImage', 'false');
        $textEl->appendChild($textControl);

        $textAlign = $doc->createElementNS(self::NS_TEXT, 'text:textAlign');
        $textAlign->setAttribute('horizontalAlignment', strtoupper($align));
        $textAlign->setAttribute('verticalAlignment', strtoupper($vAlign));
        $textAlign->setAttribute('inLineAlignment', 'BASELINE');
        $textEl->appendChild($textAlign);

        $textStyle = $doc->createElementNS(self::NS_TEXT, 'text:textStyle');
        $textStyle->setAttribute('vertical', 'false');
        $textStyle->setAttribute('nullBlock', 'false');
        $textStyle->setAttribute('charSpace', '0');
        $textStyle->setAttribute('lineSpace', '0');
        $textStyle->setAttribute('orgPoint', $this->pt($fontSizePt));
        $textStyle->setAttribute('combinedChars', 'false');
        $textEl->appendChild($textStyle);

        $transfer = $doc->createElementNS(self::NS_TEXT, 'text:transferSettings');
        $transfer->setAttribute('editOnPrintFormat', '');
        $transfer->setAttribute('editOnPrintOrder', '0');
        $textEl->appendChild($transfer);

        $data = $doc->createElementNS(self::NS_PT, 'pt:data');
        $data->appendChild($doc->createTextNode($text));
        $textEl->appendChild($data);

        $stringItem = $doc->createElementNS(self::NS_TEXT, 'text:stringItem');
        $stringItem->setAttribute('charLen', (string) mb_strlen($text, 'UTF-8'));
        $stringItem->appendChild($this->createFontInfo($doc, $fontName, $fontSizePt, $weight, $inverted));
        $textEl->appendChild($stringItem);

        $objects->appendChild($textEl);
    }

    private function createObjectStyle(
        DOMDocument $doc,
        float $x,
        float $y,
        float $w,
        float $h,
        string $penStyle,
        float $penWidthPt,
        string $brushStyle,
        string $objectName,
        int $objectSeq = 0,
        ?string $dbField = null,
    ): DOMElement {
        $objStyle = $doc->createElementNS(self::NS_PT, 'pt:objectStyle');
        $objStyle->setAttribute('x', $this->pt($x));
        $objStyle->setAttribute('y', $this->pt($y));
        $objStyle->setAttribute('width', $this->pt($w));
        $objStyle->setAttribute('height', $this->pt($h));
        $objStyle->setAttribute('backColor', '#FFFFFF');
        $objStyle->setAttribute('backPrintColorNumber', '0');
        $objStyle->setAttribute('ropMode', 'COPYPEN');
        $objStyle->setAttribute('angle', '0');
        $objStyle->setAttribute('anchor', 'TOPLEFT');
        $objStyle->setAttribute('flip', 'NONE');

        $pen = $doc->createElementNS(self::NS_PT, 'pt:pen');
        $pen->setAttribute('style', $penStyle);
        $pen->setAttribute('widthX', $this->pt($penWidthPt));
        $pen->setAttribute('widthY', $this->pt($penWidthPt));
        $pen->setAttribute('color', '#000000');
        $pen->setAttribute('printColorNumber', '1');
        $objStyle->appendChild($pen);

        $brush = $doc->createElementNS(self::NS_PT, 'pt:brush');
        $brush->setAttribute('style', $brushStyle);
        $brush->setAttribute('color', '#000000');
        $brush->setAttribute('printColorNumber', '1');
        $brush->setAttribute('id', $brushStyle === 'PATTERN' ? '1' : '0');
        $objStyle->appendChild($brush);

        $expanded = $doc->createElementNS(self::NS_PT, 'pt:expanded');
        $expanded->setAttribute('objectName', $objectName);
        if ($dbField !== null) {
            $seqId = $objectSeq > 0 ? $objectSeq : (++$this->objectSeq);
            $expanded->setAttribute('objectID', sprintf('a3%03x', $seqId & 0xFFF));
            $expanded->setAttribute('ID', (string) $seqId);
        } else {
            $expanded->setAttribute('ID', '0');
        }
        $expanded->setAttribute('lock', '0');
        $expanded->setAttribute('templateMergeTarget', 'LABELLIST');
        $expanded->setAttribute('templateMergeType', 'NONE');
        $expanded->setAttribute('templateMergeID', '0');
        if ($dbField !== null) {
            $expanded->setAttribute('dbMergeFieldStyleName', $dbField);
            $expanded->setAttribute('dbRecordOffset', '0');
        }
        $expanded->setAttribute('allowOutOfBoundsTransfer', 'false');
        $expanded->setAttribute('linkStatus', 'NONE');
        $expanded->setAttribute('linkID', '0');

        $objStyle->appendChild($expanded);

        return $objStyle;
    }

    private function createFontInfo(
        DOMDocument $doc,
        string $fontName,
        float $fontSizePt,
        int $weight,
        bool $inverted = false,
    ): DOMElement {
        $fontInfo = $doc->createElementNS(self::NS_TEXT, 'text:ptFontInfo');

        $logFont = $doc->createElementNS(self::NS_TEXT, 'text:logFont');
        $logFont->setAttribute('name', $fontName);
        $logFont->setAttribute('width', '0');
        $logFont->setAttribute('italic', 'false');
        $logFont->setAttribute('weight', (string) $weight);
        $logFont->setAttribute('charSet', '0');
        $logFont->setAttribute('pitchAndFamily', $fontName === 'Consolas' ? '49' : '34');
        $fontInfo->appendChild($logFont);

        $fontExt = $doc->createElementNS(self::NS_TEXT, 'text:fontExt');
        $fontExt->setAttribute('effect', $inverted ? 'OUTLINE' : 'NOEFFECT');
        $fontExt->setAttribute('underline', '0');
        $fontExt->setAttribute('strikeout', '0');
        $fontExt->setAttribute('size', $this->pt($fontSizePt));
        $fontExt->setAttribute('orgSize', $this->pt($fontSizePt));
        $fontExt->setAttribute('textColor', '#000000');
        $fontExt->setAttribute('textPrintColorNumber', '1');
        $fontInfo->appendChild($fontExt);

        return $fontInfo;
    }

    /**
     * @param  array<string, mixed>  $label
     */
    private function resolvePaperColor(string $preset, array $label): string
    {
        if ($preset === 'flag_12') {
            return '#ffed00';
        }

        if ($preset === 'medium_24' && (($label['category_code'] ?? '') === 'KIT' || ! empty($label['is_critical']))) {
            return '#ffed00';
        }

        return '#FFFFFF';
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $labels
     * @return array<string, mixed>
     */
    private function firstOrFallbackLabel(Collection $labels): array
    {
        return $labels->values()->first() ?? [
            'code' => 'TJKT-NET-0001',
            'name' => 'Perangkat TJKT',
            'asset_code' => 'TJKT-NET-001',
            'category_code' => 'NET',
            'factory_sn' => '',
            'meta' => '',
            'year' => now()->format('Y'),
            'is_critical' => false,
        ];
    }

    /**
     * Serialisasi XML DOMDocument dalam UTF-8 tanpa BOM & dengan tag penutup eksplisit.
     */
    private function serializeXml(DOMDocument $doc, string $errorMessage): string
    {
        $root = $doc->documentElement;
        if (! $root) {
            throw new RuntimeException($errorMessage);
        }

        $body = $doc->saveXML($root, LIBXML_NOEMPTYTAG);
        if ($body === false) {
            throw new RuntimeException($errorMessage);
        }

        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n".$body;
    }

    /**
     * Kemas peta `['nama_file' => bytes]` ke arsip ZIP datar tanpa folder pembungkus.
     *
     * @param  array<string, string>  $entries
     */
    private function packZipEntries(array $entries, string $tempPrefix): string
    {
        $tmpFile = tempnam(sys_get_temp_dir(), $tempPrefix);
        if ($tmpFile === false) {
            throw new RuntimeException('Gagal membuat file sementara ZIP P-touch.');
        }

        $zip = new ZipArchive;
        if ($zip->open($tmpFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($tmpFile);
            throw new RuntimeException('Gagal membuka ZipArchive P-touch.');
        }

        try {
            foreach ($entries as $entryName => $content) {
                $zip->addFromString($entryName, $content);
            }
            $zip->close();

            $binary = file_get_contents($tmpFile);
            if ($binary === false) {
                throw new RuntimeException('Gagal membaca hasil arsip P-touch.');
            }

            return $binary;
        } finally {
            @unlink($tmpFile);
        }
    }

    /**
     * Header stiker selaras 100% dengan preview web & kompatibel glif Segoe UI Black.
     *
     * @param  array<string, mixed>  $label
     */
    private function headerText(array $label, string $preset = 'medium_24'): string
    {
        if ($preset !== 'medium_24') {
            return 'INVENTARIS TJKT';
        }

        if (($label['category_code'] ?? '') === 'KIT') {
            return 'KIT CUSTOM TJKT';
        }

        if (! empty($label['is_critical'])) {
            return 'INVENTARIS TJKT *';
        }

        return 'INVENTARIS TJKT';
    }

    /**
     * Baris keterangan bawah (baris ke-4 opsional pada M 24mm):
     * hanya tampil bila opsi "Tampilkan Lokasi di Stiker" aktif — persis seperti preview web.
     *
     * @param  array<string, mixed>  $label
     */
    private function metaText(array $label, bool $showLocation): string
    {
        if ($showLocation && ! empty($label['meta'])) {
            return $this->cleanText((string) $label['meta']);
        }

        return '';
    }

    private function cleanText(string $value): string
    {
        $normalized = str_replace(['·', '•', '—', '–', '×'], ['-', '-', '-', '-', 'x'], $value);
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', ' ', $normalized);

        return trim((string) preg_replace('/\s+/', ' ', (string) $cleaned));
    }

    private function pt(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.').'pt';
    }
}
