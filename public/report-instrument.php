<?php
$monthNames = [
    1 => 'Januari',
    2 => 'Februari',
    3 => 'Maret',
    4 => 'April',
    5 => 'Mei',
    6 => 'Juni',
    7 => 'Juli',
    8 => 'Agustus',
    9 => 'September',
    10 => 'Oktober',
    11 => 'November',
    12 => 'Desember',
];
$today = new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta'));
$reportDate = (int) $today->format('j') . ' '
    . $monthNames[(int) $today->format('n')] . ' '
    . $today->format('Y');
$observationDate = $observationsByStage['class_observation']['observed_at'];
$observationDateTime = new DateTimeImmutable($observationDate, new DateTimeZone('Asia/Jakarta'));
$displayPrincipalName = $hasPrincipalSignatory ? $principalName : '';
$rubricItemsByCode = [];
foreach ($observationsByStage['class_observation']['scores'] as $score) {
    if (preg_match('/\A([AB])-([1-7])([a-e])\z/', (string) $score['code']) === 1) {
        $rubricItemsByCode[$score['code']] = $score;
    }
}
$rubricItems = [];
foreach (['A' => 1, 'B' => 4] as $section => $firstGroup) {
    $groupCount = $section === 'A' ? 3 : 4;
    for ($groupOffset = 0; $groupOffset < $groupCount; $groupOffset++) {
        $groupNumber = $firstGroup + $groupOffset;
        foreach (['a', 'b', 'c', 'd', 'e'] as $letter) {
            $code = $section . '-' . $groupNumber . $letter;
            if (isset($rubricItemsByCode[$code])) {
                $rubricItems[] = $rubricItemsByCode[$code];
            }
        }
    }
}
if (count($rubricItems) !== 35) {
    http_response_code(409);
    exit('Laporan instrumen membutuhkan seluruh 35 butir utama. Periksa skor observasi kelas.');
}
$templateQuestionLabels = [
    'A-1a' => 'RPP',
    'A-1b' => 'Instrumen Penilaian / Evaluasi',
    'A-1c' => 'Buku Penilaian',
    'A-1d' => 'Jurnal Mengajar',
    'A-1e' => 'Buku Paket',
    'A-2a' => 'Mengucapkan Salam dan Menanyakan Kabar Siswa',
    'A-2b' => 'Mengecek Kesiapan Siswa',
    'A-2c' => 'Mencatat Kehadiran Siswa',
    'A-2d' => 'Mengecek Kebersihan dan Kerapihan Kelas',
    'A-2e' => 'Memberikan Apresiasi Karakter (Religius dan Sosial)',
    'A-3a' => 'Memotivasi Siswa / Ice Breaking / Dinamika',
    'A-3b' => 'Pretest Materi Sebelumnya',
    'A-3c' => 'Mengaitkan Pelajaran Sebelumnya dengan yang Akan Dipelajari',
    'A-3d' => 'Menyampaikan Tujuan Pembelajaran',
    'A-3e' => 'Menjelaskan Prosedur Kegiatan Belajar yang Akan Dilakukan',
    'B-4a' => 'Menunjukkan Penguasaan Materi',
    'B-4b' => 'Mengaitkan Materi dengan Pengetahuan Lainnya',
    'B-4c' => 'Menyampaikan Materi dengan Jelas',
    'B-4d' => 'Menjelaskan secara Hirarki (Sesuai Langkah yang Direncanakan)',
    'B-4e' => 'Mengaitkan Materi Pembelajaran dengan Duniawi dan Ukhrowi',
    'B-5a' => 'Kesesuaian Model Pembelajaran (Project, Problem, Discovery, dll.)',
    'B-5b' => 'Pembelajaran Memungkinkan Tumbuhnya Kebiasaan Positif',
    'B-5c' => 'Pembelajaran Menumbuhkan Keaktifan Siswa',
    'B-5d' => 'Pembelajaran Kontekstual Terkait Fenomena / Kenyataan Sehari-hari',
    'B-5e' => 'Pembelajaran Berkesan, Menyenangkan, dan Menyentuh Hati',
    'B-6a' => 'Membuka Pembelajaran',
    'B-6b' => 'Melakukan Proses Eksplorasi',
    'B-6c' => 'Melakukan Proses Elaborasi',
    'B-6d' => 'Melakukan Proses Konfirmasi',
    'B-6e' => 'Menutup Pembelajaran',
    'B-7a' => 'Partisipasi Aktif Siswa secara Tertib',
    'B-7b' => 'Sikap Terbuka terhadap Respons Siswa',
    'B-7c' => 'Memberikan Reward',
    'B-7d' => 'Melaksanakan Aturan Tata Tertib Kelas',
    'B-7e' => '> 85% Siswa Antusias',
];
$ratingCategory = $rubricCategory === 'Amat Baik' ? 'Baik Sekali' : $rubricCategory;
$notesForReport = [];
foreach ([
    'Pra-observasi' => $observationsByStage['pre_observation']['notes'],
    'Observasi kelas' => $observationsByStage['class_observation']['notes'],
    'Tindak lanjut' => $observationsByStage['follow_up']['notes'],
    'Rekomendasi' => $observationsByStage['follow_up']['recommendations'],
] as $label => $note) {
    if (is_string($note) && trim($note) !== '') {
        $notesForReport[] = $label . ': ' . trim($note);
    }
}
$printDateLabel = 'Karawang, ' . $reportDate;
$renderSignature = static function (?string $source, string $alt): string {
    if ($source === null) {
        return '';
    }

    return '<img class="signature-image" src="'
        . htmlspecialchars($source, ENT_QUOTES, 'UTF-8')
        . '" alt="' . htmlspecialchars($alt, ENT_QUOTES, 'UTF-8') . '">';
};
$sectionLabels = [
    'A' => 'PRA PEMBELAJARAN',
    'B' => 'KEGIATAN INTI PEMBELAJARAN',
];
?>
<?php ob_start(); ?>
<!doctype html>
<html lang="id">
<head>
    <link rel="icon" type="image/png" href="/public/assets/favicon.png">
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Hasil Supervisi Guru SMAIT Al Hidayah Karawang - <?= $escape($schedule['teacher_name']) ?></title>
    <style>
        @page{size:A4 portrait;margin:8mm 12mm 10mm}
        *{box-sizing:border-box}
        body{margin:0;color:#111;font-family:"Times New Roman",serif;font-size:8pt;line-height:1.08}
        .report{width:100%;max-width:180mm;margin:0 auto}
        .screen-actions{display:flex;justify-content:flex-end;gap:8px;margin:12px auto;max-width:180mm;font-family:Arial,sans-serif}
        .screen-actions a,.screen-actions button{padding:7px 12px;border:1px solid #347451;border-radius:4px;background:#fff;color:#245a3d;text-decoration:none;font-size:13px;cursor:pointer}
        .screen-actions .primary{background:#176b45;color:#fff}
        .heading{width:100%;margin:0 0 6px;border-collapse:collapse}
        .heading td{vertical-align:middle}
        .heading .logo-cell,.heading .logo-spacer{width:19mm}
        .heading .logo-cell{text-align:left}
        .heading .heading-copy{text-align:center}
        .heading-logo{display:block;width:17mm;height:17mm;object-fit:contain}
        .heading h1{font-size:12pt;line-height:1.05;margin:0;font-weight:bold;text-transform:uppercase;white-space:nowrap}
        .identity{width:100%;margin:0 0 5px;border-collapse:collapse;font-size:8pt}
        .identity td{padding:1px 3px;vertical-align:top}
        .identity .label{width:28%;white-space:nowrap}
        .rubric{width:100%;border-collapse:collapse;table-layout:fixed;font-size:7pt;line-height:1.02}
        .rubric col.no{width:3%}
        .rubric col.question{width:52.3%}
        .rubric col.mark{width:5.1%}
        .rubric col.notes{width:24.3%}
        .rubric th,.rubric td{border:1px solid #222;padding:1px 2px;vertical-align:middle}
        .rubric thead{display:table-header-group}
        .rubric thead th{text-align:center;font-weight:bold}
        .rubric .section td{font-weight:bold;text-align:left;background:#e8e8e8}
        .rubric .number{text-align:center}
        .rubric .score{text-align:center;font-family:"DejaVu Sans",sans-serif;font-size:9pt}
        .rubric .selected{font-weight:bold}
        .rubric .question-text{overflow-wrap:anywhere}
        .totals td{font-weight:bold}
        .total-score-label{text-align:right}
        .final-score-label{text-align:left}
        .legend{width:100%;margin-top:4px;border-collapse:collapse;table-layout:fixed;font-size:7pt}
        .legend td{width:33.333%;border:1px solid #222;padding:3px;vertical-align:top}
        .legend-title{font-weight:bold}
        .notes{white-space:pre-wrap;overflow-wrap:anywhere;min-height:25px;margin-top:2px}
        .signatures{width:100%;margin-top:8px;border-collapse:collapse;table-layout:fixed;font-size:7.5pt;text-align:center;page-break-inside:avoid;break-inside:avoid}
        .signatures td{width:<?= $hasPrincipalSignatory ? '33.333%' : '50%' ?>;vertical-align:top;padding:0 4px}
        .location{height:14px;text-align:right}
        .signature-space{height:86px;text-align:center;vertical-align:middle}
        .signature-image{display:inline-block;max-width:180px;max-height:80px;vertical-align:middle}
        .signature-name{display:inline-block;min-width:115px;border-top:1px solid #111;padding-top:2px;text-decoration:underline}
        .signature-title{min-height:20px}
        @media screen{
            body{background:#f3f5f4;padding:16px}
            .report{background:#fff;padding:10mm;box-shadow:0 2px 14px rgba(0,0,0,.12)}
        }
        @media print{
            .screen-actions{display:none!important}
            body{background:#fff}
            .report{max-width:none;padding:0;box-shadow:none}
            .rubric tr,.legend tr,.signatures tr{break-inside:avoid}
        }
    </style>
</head>
<body>
    <?php if (!$isPdfDownload): ?>
        <nav class="screen-actions" aria-label="Aksi laporan">
            <a href="reports.php">Kembali</a>
            <a class="primary" href="report.php?schedule_id=<?= (int) $scheduleId ?>&amp;download=pdf">Unduh PDF</a>
            <button type="button" onclick="window.print()">Cetak</button>
        </nav>
    <?php endif; ?>
    <main class="report">
        <table class="heading" role="presentation">
            <tbody>
                <tr>
                    <td class="logo-cell">
                        <img class="heading-logo" src="assets/images/logo-sekolah.svg" alt="Logo sekolah">
                    </td>
                    <td class="heading-copy">
                        <h1>HASIL SUPERVISI GURU SMAIT AL HIDAYAH KARAWANG</h1>
                    </td>
                    <td class="logo-spacer"></td>
                </tr>
            </tbody>
        </table>

        <table class="identity" aria-label="Identitas supervisi">
            <tbody>
                <tr>
                    <td class="label">Nama Guru:</td>
                    <td><?= $escape($schedule['teacher_name']) ?></td>
                </tr>
                <tr>
                    <td class="label">Mata Pelajaran:</td>
                    <td><?= $escape($schedule['subject'] ?? '-') ?></td>
                </tr>
                <tr>
                    <td class="label">Kelas / Semester:</td>
                    <td><?= $escape($schedule['class_name'] ?? '-') ?> / <?= $escape($schedule['semester'] ?? '-') ?></td>
                </tr>
                <tr>
                    <td class="label">Tanggal Pelaksanaan:</td>
                    <td><?= $escape($observationDateTime->format('d-m-Y')) ?></td>
                </tr>
            </tbody>
        </table>

        <table class="rubric" aria-label="Rubrik supervisi guru">
            <colgroup>
                <col class="no">
                <col class="question">
                <col class="mark">
                <col class="mark">
                <col class="mark">
                <col class="mark">
                <col class="notes">
            </colgroup>
            <thead>
                <tr>
                    <th rowspan="2">NO</th>
                    <th rowspan="2">PERTANYAAN</th>
                    <th colspan="4">SKOR JAWABAN</th>
                    <th rowspan="2">CATATAN</th>
                </tr>
                <tr>
                    <th>4</th><th>3</th><th>2</th><th>1</th>
                </tr>
            </thead>
            <tbody>
                <?php $currentSection = null; $previousGroup = null; ?>
                <?php foreach ($rubricItems as $item): ?>
                    <?php
                    preg_match('/\A([AB])-([1-7])([a-e])\z/', (string) $item['code'], $codeParts);
                    $section = $codeParts[1];
                    $groupNumber = (int) $codeParts[2];
                    $letter = $codeParts[3];
                    if ($section !== $currentSection):
                        $currentSection = $section;
                        $previousGroup = null;
                    ?>
                        <tr class="section">
                            <td>A</td>
                            <td colspan="6"><?= $escape($sectionLabels[$section]) ?></td>
                        </tr>
                    <?php endif; ?>
                    <tr>
                        <td class="number"><?= $previousGroup === $groupNumber ? '' : $groupNumber ?></td>
                        <td class="question-text"><?= $escape($letter . '. ' . ($templateQuestionLabels[$item['code']] ?? $item['name'])) ?></td>
                        <?php for ($rating = 4; $rating >= 1; $rating--): ?>
                            <td class="score <?= (int) $item['score'] === $rating ? 'selected' : '' ?>">
                                <?= (int) $item['score'] === $rating ? '✓' : '' ?>
                            </td>
                        <?php endfor; ?>
                        <td><?= $item['notes'] !== null ? nl2br($escape($item['notes'])) : '' ?></td>
                    </tr>
                    <?php $previousGroup = $groupNumber; ?>
                <?php endforeach; ?>
                <tr class="totals">
                    <td colspan="2" class="total-score-label">TOTAL NILAI</td>
                    <td colspan="5"><?= number_format($rubricTotalScore, 0, ',', '.') ?></td>
                </tr>
                <tr class="totals">
                    <td colspan="7" class="final-score-label">
                        NILAI AKHIR (Total Nilai Skor : 140) x 100 =
                        <?= $rubricScore === null ? '-' : number_format($rubricScore, 2, ',', '.') ?>
                    </td>
                </tr>
            </tbody>
        </table>

        <table class="legend" aria-label="Keterangan nilai dan catatan">
            <tbody>
                <tr>
                    <td>
                        <div class="legend-title">Keterangan:</div>
                        4 : Sangat Baik<br>
                        3 : Baik<br>
                        2 : Cukup<br>
                        1 : Kurang
                    </td>
                    <td>
                        <div class="legend-title">Keterangan Nilai Akhir:</div>
                        91–100 = Baik Sekali<br>
                        81–90 = Baik<br>
                        71–80 = Cukup<br>
                        &lt; 71 = Kurang
                        <?php if ($ratingCategory !== null): ?>
                            <div class="legend-title" style="margin-top:3px">Hasil: <?= $escape($ratingCategory) ?></div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div class="legend-title">Catatan:</div>
                        <div class="notes"><?= $notesForReport === [] ? '' : $escape(implode("\n\n", $notesForReport)) ?></div>
                    </td>
                </tr>
            </tbody>
        </table>

        <table class="signatures" aria-label="Pengesahan">
            <tbody>
                <tr>
                    <?php if ($hasPrincipalSignatory): ?>
                        <td colspan="2"></td>
                        <td class="location"><?= $escape($printDateLabel) ?></td>
                    <?php else: ?>
                        <td colspan="2" class="location"><?= $escape($printDateLabel) ?></td>
                    <?php endif; ?>
                </tr>
                <tr>
                    <td class="signature-title">Yang Disupervisi,</td>
                    <td class="signature-title">Supervisor,</td>
                    <?php if ($hasPrincipalSignatory): ?>
                        <td class="signature-title">Mengetahui,<br>Kepala Sekolah</td>
                    <?php endif; ?>
                </tr>
                <tr>
                    <td class="signature-space"><?= $renderSignature($teacherSignatureSource, 'Tanda tangan guru') ?></td>
                    <td class="signature-space"><?= $renderSignature($supervisorSignatureSource, 'Tanda tangan supervisor') ?></td>
                    <?php if ($hasPrincipalSignatory): ?>
                        <td class="signature-space"><?= $renderSignature($schoolSignatureSource, 'Tanda tangan kepala sekolah') ?></td>
                    <?php endif; ?>
                </tr>
                <tr>
                    <td><span class="signature-name">(<?= $escape($schedule['teacher_name']) ?>)</span></td>
                    <td><span class="signature-name">(<?= $escape($schedule['reviewer_name'] ?? 'Supervisor') ?>)</span></td>
                    <?php if ($hasPrincipalSignatory): ?>
                        <td><span class="signature-name">(<?= $escape($displayPrincipalName) ?>)</span></td>
                    <?php endif; ?>
                </tr>
            </tbody>
        </table>
    </main>
</body>
</html>
<?php
$reportHtml = ob_get_clean();
if (!is_string($reportHtml)) {
    http_response_code(500);
    exit('Laporan gagal disiapkan.');
}
if (!$isPdfDownload) {
    echo $reportHtml;
    exit;
}

$autoloadPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
if (!is_file($autoloadPath)) {
    http_response_code(500);
    exit('Pustaka PDF belum terpasang di server.');
}
require_once $autoloadPath;
$pdfOptions = new \Dompdf\Options();
$pdfOptions->set('isRemoteEnabled', false);
$pdfOptions->set('defaultFont', 'DejaVu Sans');
$pdfOptions->set('chroot', dirname(__DIR__));
$dompdf = new \Dompdf\Dompdf($pdfOptions);
$dompdf->setBasePath(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR);
$dompdf->loadHtml($reportHtml, 'UTF-8');
$dompdf->setPaper('A4', 'portrait');
$dompdf->render();
header('Cache-Control: private, no-store');
$dompdf->stream($downloadFilename, ['Attachment' => true]);
exit;
