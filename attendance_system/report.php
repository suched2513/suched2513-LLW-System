<?php
require_once 'functions.php';
checkLogin();

$teacher_id = $_SESSION['teacher_id'];
$pageTitle = 'สรุปภาพรวมรายวิชา';
$pageSubtitle = 'สรุปยอดรวมสถานะการเช็คชื่อแยกตามนักเรียน';

// Admin เห็นทุกวิชา
$subject_filter_tid = $_SESSION['llw_role'] === 'super_admin' ? 0 : (int)$teacher_id;
$selected_semester = isset($_GET['semester']) ? (int)$_GET['semester'] : 0;
$subjects = getTeacherSubjects($subject_filter_tid, $pdo, $selected_semester);
$current_sem = llw_current_semester();
// เรียงให้วิชาของภาคเรียนปัจจุบันขึ้นก่อนใน dropdown
usort($subjects, function ($a, $b) use ($current_sem) {
    $aCur = ((int)($a['semester'] ?? 1) === $current_sem) ? 0 : 1;
    $bCur = ((int)($b['semester'] ?? 1) === $current_sem) ? 0 : 1;
    if ($aCur !== $bCur) return $aCur <=> $bCur;
    $semCmp = ((int)($b['semester'] ?? 1)) <=> ((int)($a['semester'] ?? 1));
    if ($semCmp !== 0) return $semCmp;
    return strcmp((string)($a['subject_code'] ?? ''), (string)($b['subject_code'] ?? ''));
});
$selected_subject_id = $_GET['subject_id'] ?? '';
$_defTerm = llw_get_term_dates($pdo, llw_current_academic_year(), $selected_semester > 0 ? $selected_semester : $current_sem);
$start_date = $_GET['start_date'] ?? $_defTerm['start'];
$end_date = $_GET['end_date'] ?? $_defTerm['end'];

$report_data = []; $subject_info = null; $total_sessions = 0; $alt_attendance = null;
$is_all_subjects = ($selected_subject_id === 'all');

/**
 * ดึงจำนวนคาบและสรุปเวลาเรียนของนักเรียนใน 1 รายวิชา
 */
function fetchSubjectAttendanceReport(PDO $pdo, array $subj, string $startDate, string $endDate): array {
    $sid = $subj['id'];
    $s2 = $pdo->prepare("SELECT COUNT(DISTINCT CONCAT(date,'_',period)) FROM att_attendance WHERE subject_id=:sid AND date BETWEEN :sd AND :ed");
    $s2->execute(['sid' => $sid, 'sd' => $startDate, 'ed' => $endDate]);
    $sessions = (int)$s2->fetchColumn();

    if (!empty($subj['is_elective'])) {
        $stmt = $pdo->prepare("
            SELECT
                s.student_id, s.name,
                SUM(CASE WHEN a.status='มา'  THEN 1 ELSE 0 END) as count_come,
                SUM(CASE WHEN a.status='ขาด' THEN 1 ELSE 0 END) as count_absent,
                SUM(CASE WHEN a.status='ลา'  THEN 1 ELSE 0 END) as count_leave,
                SUM(CASE WHEN a.status='โดด' THEN 1 ELSE 0 END) as count_skip,
                SUM(CASE WHEN a.status='สาย' THEN 1 ELSE 0 END) as count_late,
                COUNT(a.id) as total_attendance
            FROM att_students s
            JOIN att_subject_students ss ON ss.student_id=s.id AND ss.subject_id=:subject_id
            LEFT JOIN att_attendance a ON a.student_id=s.id
                AND a.subject_id=:subject_id2
                AND a.date BETWEEN :start_date AND :end_date
            WHERE s.status = 'active'
            GROUP BY s.id ORDER BY s.student_id ASC
        ");
        $stmt->execute(['subject_id' => $sid, 'subject_id2' => $sid, 'start_date' => $startDate, 'end_date' => $endDate]);
    } else {
        $stmt = $pdo->prepare("
            SELECT
                s.student_id, s.name,
                SUM(CASE WHEN a.status='มา'  THEN 1 ELSE 0 END) as count_come,
                SUM(CASE WHEN a.status='ขาด' THEN 1 ELSE 0 END) as count_absent,
                SUM(CASE WHEN a.status='ลา'  THEN 1 ELSE 0 END) as count_leave,
                SUM(CASE WHEN a.status='โดด' THEN 1 ELSE 0 END) as count_skip,
                SUM(CASE WHEN a.status='สาย' THEN 1 ELSE 0 END) as count_late,
                COUNT(a.id) as total_attendance
            FROM att_students s
            LEFT JOIN att_attendance a ON s.id=a.student_id
                AND a.subject_id=:subject_id
                AND a.date BETWEEN :start_date AND :end_date
            WHERE s.classroom=:classroom
              AND s.status = 'active'
              AND s.student_id REGEXP '^[0-9]+$'
              AND s.student_id NOT IN (SELECT subject_code FROM att_subjects)
            GROUP BY s.id ORDER BY s.student_id ASC
        ");
        $stmt->execute(['subject_id' => $sid, 'start_date' => $startDate, 'end_date' => $endDate, 'classroom' => $subj['classroom']]);
    }
    return ['sessions' => $sessions, 'rows' => $stmt->fetchAll()];
}

if ($is_all_subjects) {
    // ระบุเทอมที่สอดคล้องกับช่วงวันที่ (ถ้ามีวิชาเทอมนั้น) เพื่อไม่ให้ดึงเทอมเก่ามาปน
    $t2 = llw_get_term_dates($pdo, llw_current_academic_year(), 2);
    $t1 = llw_get_term_dates($pdo, llw_current_academic_year(), 1);
    $targetSem = ($start_date >= $t2['start']) ? 2 : (($end_date <= $t1['end']) ? 1 : 0);

    $allSubjList = $subjects;
    if ($targetSem > 0) {
        $semFiltered = array_values(array_filter($subjects, fn($s) => (int)($s['semester'] ?? 1) === $targetSem));
        if (!empty($semFiltered)) {
            $allSubjList = $semFiltered;
        }
    }

    // เรียงตามห้องเรียน (ม.1/1 -> ม.6/2) แล้วตามรหัสวิชา
    usort($allSubjList, function ($a, $b) {
        $c = strnatcmp((string)($a['classroom'] ?? ''), (string)($b['classroom'] ?? ''));
        return $c !== 0 ? $c : strcmp((string)($a['subject_code'] ?? ''), (string)($b['subject_code'] ?? ''));
    });

    foreach ($allSubjList as $subj) {
        $res = fetchSubjectAttendanceReport($pdo, $subj, $start_date, $end_date);
        $sess = $res['sessions'];
        if ($sess > $total_sessions) $total_sessions = $sess;
        foreach ($res['rows'] as $r) {
            $r['classroom'] = $subj['classroom'];
            $r['subject_code'] = $subj['subject_code'];
            $r['subject_name'] = $subj['subject_name'];
            $r['subject_sessions'] = $sess;
            $report_data[] = $r;
        }
    }
} elseif ($selected_subject_id) {
    $subject_info = getSubjectById($selected_subject_id, $pdo);
    if ($subject_info) {
        $res = fetchSubjectAttendanceReport($pdo, $subject_info, $start_date, $end_date);
        $total_sessions = $res['sessions'];
        $report_data = $res['rows'];

        // หากไม่พบการเช็คชื่อในช่วงวันที่ที่เลือก ให้ตรวจสอบว่าวิชานี้มีข้อมูลในช่วงวันที่อื่นหรือไม่
        if ($total_sessions === 0) {
            $sAlt = $pdo->prepare("SELECT MIN(date) AS min_d, MAX(date) AS max_d, COUNT(DISTINCT CONCAT(date,'_',period)) AS cnt FROM att_attendance WHERE subject_id=:sid");
            $sAlt->execute(['sid'=>$selected_subject_id]);
            $altRow = $sAlt->fetch();
            if ($altRow && (int)$altRow['cnt'] > 0) {
                $alt_attendance = $altRow;
            }
        }
    }
}

// Export CSV
if (isset($_GET['export']) && $_GET['export'] == 'csv' && ($is_all_subjects || ($selected_subject_id && $subject_info))) {
    $codeLabel = $is_all_subjects ? 'AllSubjects' : $subject_info['subject_code'];
    $filename = "Summary_" . $codeLabel . "_" . date('Ymd_His') . ".csv";
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo "\xEF\xBB\xBF";
    $output = fopen('php://output', 'w');
    if ($is_all_subjects) {
        fputcsv($output, ['ห้อง', 'รหัสวิชา', 'ชื่อวิชา', 'รหัสนักเรียน', 'ชื่อ-สกุล', 'มา', 'ขาด', 'ลา', 'โดด', 'สาย', 'คาบที่เรียน', '% มาเรียน']);
        foreach ($report_data as $row) {
            $sCnt = (int)($row['subject_sessions'] ?? 0);
            $rt = $sCnt > 0 ? round(($row['count_come'] / $sCnt) * 100, 1) : 0;
            fputcsv($output, [$row['classroom'], $row['subject_code'], $row['subject_name'], $row['student_id'], $row['name'], $row['count_come'], $row['count_absent'], $row['count_leave'], $row['count_skip'], $row['count_late'], $sCnt, $rt . '%']);
        }
    } else {
        fputcsv($output, ['รหัสนักเรียน', 'ชื่อ-สกุล', 'มา', 'ขาด', 'ลา', 'โดด', 'สาย', 'รวม']);
        foreach ($report_data as $row) {
            fputcsv($output, [$row['student_id'], $row['name'], $row['count_come'], $row['count_absent'], $row['count_leave'], $row['count_skip'], $row['count_late'], $row['total_attendance']]);
        }
    }
    fclose($output); exit();
}

require_once '../components/layout_start.php';
?>

<style>
@media print {
    .no-print { display: none !important; }
    body { background: #fff !important; font-family: 'Sarabun', sans-serif; }
    @page { size: A4 portrait; margin: 12mm; }
    .print-header { display: block !important; }
    .bg-rose-50\/40 { background: #fff5f5 !important; }
    table { font-size: 11px; }
    th, td { padding: 4px 8px !important; }
    .rounded-3xl, .rounded-2xl, .rounded-xl { border-radius: 0 !important; }
    .shadow-sm, .shadow-lg { box-shadow: none !important; }
    .overflow-x-auto { overflow: visible !important; }
    .divide-y > * { border-top: 1px solid #e2e8f0 !important; }
    thead { background: #f1f5f9 !important; }
    .text-rose-700 { color: #be123c !important; }
    .text-emerald-600 { color: #16a34a !important; }
    .text-rose-600 { color: #dc2626 !important; }
    .text-amber-600 { color: #d97706 !important; }
    .text-violet-600 { color: #7c3aed !important; }
    .text-orange-600 { color: #ea580c !important; }
    .text-blue-600 { color: #2563eb !important; }
    .bg-rose-600 { background: #dc2626 !important; color: #fff !important; }
    .bg-emerald-50 { background: #ecfdf5 !important; }
    .border-emerald-100 { border-color: #d1fae5 !important; }
    .w-16.h-1 { display: none !important; } /* ซ่อน progress bar */
    .px-8 { padding-left: 8px !important; padding-right: 8px !important; }
    .px-4 { padding-left: 4px !important; padding-right: 4px !important; }
}
.print-header { display: none; }
</style>

<div class="flex flex-col gap-8">
    <!-- Filter -->
    <div class="bg-white p-6 rounded-3xl shadow-sm border border-slate-100 no-print">
        <form method="GET" class="grid grid-cols-1 md:grid-cols-4 gap-4 items-end">
            <div class="md:col-span-2">
                <label class="block text-xs font-bold text-gray-400 uppercase tracking-wider mb-2">เลือกวิชา</label>
                <select name="subject_id" class="w-full bg-slate-50 border border-slate-200 rounded-xl px-4 py-2.5 text-sm focus:ring-2 focus:ring-blue-400 outline-none" required>
                    <option value="">-- เลือกวิชา --</option>
                    <option value="all" <?= $is_all_subjects ? 'selected' : '' ?>>ทั้งหมด (ทุกวิชาที่สอน เรียงตามห้อง)</option>
                    <?php foreach($subjects as $subj): ?>
                        <option value="<?= $subj['id'] ?>" <?= $selected_subject_id == $subj['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars('[เทอม ' . ($subj['semester'] ?? 1) . '] ' . $subj['subject_code'] . ' - ' . $subj['subject_name'] . ' (' . $subj['classroom'] . ')') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="block text-xs font-bold text-gray-400 uppercase tracking-wider mb-2">ตั้งแต่</label>
                <input type="date" name="start_date" value="<?= $start_date ?>" class="w-full bg-slate-50 border border-slate-200 rounded-xl px-4 py-2.5 text-sm focus:ring-2 focus:ring-blue-400 outline-none">
            </div>
            <div class="flex gap-2">
                <div class="flex-1">
                    <label class="block text-xs font-bold text-gray-400 uppercase tracking-wider mb-2">ถึง</label>
                    <input type="date" name="end_date" value="<?= $end_date ?>" class="w-full bg-slate-50 border border-slate-200 rounded-xl px-4 py-2.5 text-sm focus:ring-2 focus:ring-blue-400 outline-none">
                </div>
                <button type="submit" class="bg-blue-600 text-white px-6 py-2.5 rounded-xl hover:bg-blue-700 transition font-bold shadow-lg shadow-blue-100"><i class="bi bi-search"></i></button>
            </div>
            <div class="md:col-span-4">
                <?= llw_render_term_preset_bar($pdo, 'start_date', 'end_date') ?>
            </div>
        </form>
    </div>

    <?php if (($is_all_subjects && !empty($report_data)) || ($selected_subject_id && $subject_info)):
        $ms_count = count(array_filter($report_data, function ($r) use ($is_all_subjects, $total_sessions) {
            $sess = $is_all_subjects ? (int)($r['subject_sessions'] ?? 0) : $total_sessions;
            return $sess > 0 && round(($r['count_come'] / $sess) * 100, 1) < 80;
        }));
        $warn_count = count(array_filter($report_data, function ($r) use ($is_all_subjects, $total_sessions) {
            $sess = $is_all_subjects ? (int)($r['subject_sessions'] ?? 0) : $total_sessions;
            if ($sess <= 0) return false;
            $rt = round(($r['count_come'] / $sess) * 100, 1);
            return $rt >= 80 && $rt < 85;
        }));
    ?>

    <?php if ($total_sessions === 0 && $alt_attendance): ?>
    <?php
        $subjSem = (int)($subject_info['semester'] ?? 1);
        $subjYr  = (int)($subject_info['academic_year'] ?? llw_current_academic_year());
        $subjTerm = llw_get_term_dates($pdo, $subjYr, $subjSem);
    ?>
    <div class="bg-amber-50 border border-amber-200 rounded-2xl px-6 py-4 flex flex-wrap items-center justify-between gap-4 no-print">
        <div class="flex items-center gap-4">
            <div class="w-10 h-10 bg-amber-500 rounded-xl flex items-center justify-center text-white text-lg shrink-0"><i class="bi bi-calendar-x-fill"></i></div>
            <div>
                <p class="font-bold text-amber-900">ไม่พบการเช็คชื่อในช่วงวันที่ที่เลือก (วิชานี้เป็นวิชาเทอม <?= $subjSem ?>)</p>
                <p class="text-xs text-amber-700 mt-0.5">พบประวัติเช็คชื่อจริงทั้งหมด <strong><?= (int)$alt_attendance['cnt'] ?> คาบ</strong> ในช่วง <?= date('d/m/Y', strtotime($alt_attendance['min_d'])) ?> ถึง <?= date('d/m/Y', strtotime($alt_attendance['max_d'])) ?></p>
            </div>
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="?subject_id=<?= urlencode((string)$selected_subject_id) ?>&start_date=<?= urlencode($alt_attendance['min_d']) ?>&end_date=<?= urlencode($alt_attendance['max_d']) ?>"
               class="bg-amber-600 text-white px-4 py-2 rounded-xl text-xs font-bold hover:bg-amber-700 transition shadow-sm">
                <i class="bi bi-clock-history mr-1"></i> ดูข้อมูลช่วงที่มีการเช็คชื่อจริง
            </a>
            <a href="?subject_id=<?= urlencode((string)$selected_subject_id) ?>&start_date=<?= urlencode($subjTerm['start']) ?>&end_date=<?= urlencode($subjTerm['end']) ?>"
               class="bg-white border border-amber-300 text-amber-800 px-4 py-2 rounded-xl text-xs font-bold hover:bg-amber-100 transition">
                ปรับเป็นช่วงเทอม <?= $subjSem ?>
            </a>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($ms_count > 0 || $warn_count > 0): ?>
    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 no-print">
        <?php if ($ms_count > 0): ?>
        <div class="bg-rose-50 border border-rose-200 rounded-2xl px-6 py-4 flex items-center gap-4">
            <div class="w-10 h-10 bg-rose-500 rounded-xl flex items-center justify-center text-white text-lg shrink-0"><i class="bi bi-exclamation-triangle-fill"></i></div>
            <div>
                <p class="font-black text-rose-700">ติด มส. (&lt;80%) จำนวน <?= $ms_count ?> คน</p>
                <p class="text-xs text-rose-500 mt-0.5">มาเรียนน้อยกว่า 80% จากทั้งหมด <?= $total_sessions ?> คาบ</p>
            </div>
        </div>
        <?php endif; ?>
        <?php if ($warn_count > 0): ?>
        <div class="bg-amber-50 border border-amber-200 rounded-2xl px-6 py-4 flex items-center gap-4">
            <div class="w-10 h-10 bg-amber-500 rounded-xl flex items-center justify-center text-white text-lg shrink-0"><i class="bi bi-bell-fill"></i></div>
            <div>
                <p class="font-black text-amber-800">เฝ้าระวัง / เสี่ยง มส. (80–84.9%) จำนวน <?= $warn_count ?> คน</p>
                <p class="text-xs text-amber-600 mt-0.5">แจ้งเตือนล่วงหน้าก่อนเวลาเรียนต่ำกว่า 80%</p>
            </div>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- Print Header (แสดงเฉพาะตอนพิมพ์) -->
    <div class="print-header" style="border:2px solid #dc2626;border-radius:8px;padding:12px 16px;margin-bottom:12px;">
        <div style="text-align:center;font-size:16px;font-weight:900;color:#1e293b;margin-bottom:4px;">
            รายงานสรุปนักเรียนที่ติด มส. (เวลาเรียนไม่ถึง 80%)
        </div>
        <div style="text-align:center;font-size:12px;color:#475569;">
            <?php if ($is_all_subjects): ?>
                ทุกวิชาที่สอน (เรียงตามห้อง)
            <?php else: ?>
                วิชา <?= htmlspecialchars($subject_info['subject_code'] . ' ' . $subject_info['subject_name']) ?>
                &nbsp;|&nbsp; ห้อง <?= htmlspecialchars($subject_info['classroom']) ?>
                &nbsp;|&nbsp; เรียนไปแล้ว <?= $total_sessions ?> คาบ
            <?php endif; ?>
            &nbsp;|&nbsp; ช่วงเวลา <?= date('d/m/Y', strtotime($start_date)) ?> – <?= date('d/m/Y', strtotime($end_date)) ?>
        </div>
        <div style="text-align:center;font-size:11px;color:#dc2626;margin-top:4px;font-weight:700;">
            มีนักเรียนติด มส. จำนวน <?= $ms_count ?> คน
        </div>
    </div>

    <div class="bg-white rounded-3xl shadow-sm border border-slate-100 overflow-hidden" id="report-table-wrap">
        <div class="px-8 py-6 border-b border-slate-50 flex flex-wrap items-center justify-between gap-4 no-print">
            <div>
                <?php if ($is_all_subjects): ?>
                    <h3 class="font-bold text-slate-800 text-lg">ทุกวิชาที่สอน (เรียงตามห้อง)</h3>
                    <p class="text-xs text-slate-400 font-bold uppercase tracking-widest mt-1">สรุปยอดสะสมแยกตามห้องและรายวิชา | เกณฑ์ มส. &lt; 80%</p>
                <?php else: ?>
                    <h3 class="font-bold text-slate-800 text-lg"><?= htmlspecialchars($subject_info['subject_name']) ?></h3>
                    <p class="text-xs text-slate-400 font-bold uppercase tracking-widest mt-1">ห้อง <?= $subject_info['classroom'] ?> — สรุปยอดสะสม | เรียนไปแล้ว <?= $total_sessions ?> คาบ | เกณฑ์ มส. &lt; 80%</p>
                <?php endif; ?>
            </div>
            <div class="flex flex-wrap gap-2">
                <a href="report.php?subject_id=<?= urlencode((string)$selected_subject_id) ?>&start_date=<?= urlencode($start_date) ?>&end_date=<?= urlencode($end_date) ?>&export=csv" class="bg-emerald-50 text-emerald-600 px-4 py-2 rounded-xl text-xs font-bold hover:bg-emerald-100 transition border border-emerald-100 flex items-center gap-2">
                    <i class="bi bi-file-earmark-spreadsheet-fill"></i> Export CSV
                </a>
                <button onclick="printMasOnly()" class="bg-rose-600 text-white px-4 py-2 rounded-xl text-xs font-bold hover:bg-rose-700 transition flex items-center gap-2 shadow-md shadow-rose-100">
                    <i class="bi bi-printer-fill"></i> พิมพ์เฉพาะ มส.
                </button>
                <button onclick="window.print()" class="bg-slate-700 text-white px-4 py-2 rounded-xl text-xs font-bold hover:bg-slate-800 transition flex items-center gap-2">
                    <i class="bi bi-printer"></i> พิมพ์ทั้งหมด
                </button>
            </div>
        </div>

        <!-- ตัวกรองเกณฑ์เวลาเรียน (%) -->
        <div class="px-8 py-4 bg-slate-50/70 border-b border-slate-100 flex flex-wrap items-center justify-between gap-3 no-print">
            <div class="flex flex-wrap items-center gap-2">
                <span class="text-xs font-bold text-slate-500 mr-1"><i class="bi bi-funnel-fill text-blue-500 mr-1"></i> กรองเวลาเรียน:</span>
                <button type="button" onclick="filterByRate(null)" data-rate-btn="all" class="rate-filter-btn px-3 py-1.5 rounded-lg text-xs font-bold bg-blue-600 text-white transition">ทั้งหมด</button>
                <button type="button" onclick="filterByRate(60)" data-rate-btn="60" class="rate-filter-btn px-3 py-1.5 rounded-lg text-xs font-bold bg-white border border-slate-200 text-slate-600 hover:bg-rose-50 hover:text-rose-700 transition">ต่ำกว่า 60%</button>
                <button type="button" onclick="filterByRate(70)" data-rate-btn="70" class="rate-filter-btn px-3 py-1.5 rounded-lg text-xs font-bold bg-white border border-slate-200 text-slate-600 hover:bg-rose-50 hover:text-rose-700 transition">ต่ำกว่า 70%</button>
                <button type="button" onclick="filterByRate(80)" data-rate-btn="80" class="rate-filter-btn px-3 py-1.5 rounded-lg text-xs font-bold bg-white border border-slate-200 text-slate-600 hover:bg-rose-50 hover:text-rose-700 transition">ต่ำกว่า 80% (มส.)</button>
                <button type="button" onclick="filterByRate(85)" data-rate-btn="85" class="rate-filter-btn px-3 py-1.5 rounded-lg text-xs font-bold bg-white border border-slate-200 text-slate-600 hover:bg-amber-50 hover:text-amber-700 transition">ต่ำกว่า 85% (เสี่ยง มส.)</button>
                <div class="flex items-center gap-1.5 ml-1">
                    <span class="text-xs text-slate-400">กำหนดเอง &lt;</span>
                    <input type="number" id="customRateInput" min="1" max="100" step="1" placeholder="%" oninput="filterByCustomRate(this.value)"
                           class="w-16 bg-white border border-slate-200 rounded-lg px-2 py-1 text-xs font-bold text-center focus:ring-2 focus:ring-blue-400 outline-none">
                    <span class="text-xs text-slate-400">%</span>
                </div>
            </div>
            <div class="text-xs font-bold text-slate-500">
                แสดง <span id="visibleRowCount" class="text-blue-600"><?= count($report_data) ?></span> จาก <?= count($report_data) ?> คน
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-50 text-xs text-left">
                <thead class="bg-slate-50/50 text-xs font-black text-slate-400 uppercase tracking-widest">
                    <tr>
                        <?php if ($is_all_subjects): ?>
                        <th class="px-6 py-4">ห้อง / วิชา</th>
                        <?php endif; ?>
                        <th class="px-8 py-4">รหัสนักเรียน</th>
                        <th class="px-8 py-4">ชื่อ-สกุล</th>
                        <th class="px-4 py-4 text-center text-emerald-600">มา</th>
                        <th class="px-4 py-4 text-center text-rose-600">ขาด</th>
                        <th class="px-4 py-4 text-center text-amber-600">ลา</th>
                        <th class="px-4 py-4 text-center text-violet-600">โดด</th>
                        <th class="px-4 py-4 text-center text-orange-600">สาย</th>
                        <th class="px-8 py-4 text-center text-blue-600">% มาเรียน</th>
                        <th class="px-4 py-4 text-center text-rose-700">มส.</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-50">
                    <?php foreach($report_data as $row):
                        $row_sessions = $is_all_subjects ? (int)($row['subject_sessions'] ?? 0) : $total_sessions;
                        $rate = $row_sessions > 0 ? round(($row['count_come'] / $row_sessions) * 100, 1) : 0;
                        $rc   = $rate >= 80 ? 'emerald' : ($rate >= 60 ? 'amber' : 'rose');
                        $is_ms = $rate < 80 && $row_sessions > 0;
                    ?>
                    <tr class="report-student-row hover:bg-slate-50 transition <?= $is_ms ? 'bg-rose-50/40' : '' ?>" data-ms="<?= $is_ms ? '1' : '0' ?>" data-rate="<?= $rate ?>" data-sessions="<?= $row_sessions ?>">
                        <?php if ($is_all_subjects): ?>
                        <td class="px-6 py-4 whitespace-nowrap">
                            <span class="inline-block px-2 py-0.5 rounded-lg bg-blue-50 text-blue-700 font-bold text-xs"><?= htmlspecialchars($row['classroom']) ?></span>
                            <div class="text-[11px] text-slate-400 mt-0.5"><?= htmlspecialchars($row['subject_code'] . ' (' . $row_sessions . ' คาบ)') ?></div>
                        </td>
                        <?php endif; ?>
                        <td class="px-8 py-4 font-mono font-bold text-slate-500 uppercase"><?= $row['student_id'] ?></td>
                        <td class="px-8 py-4 font-bold <?= $is_ms ? 'text-rose-700' : 'text-slate-700' ?>"><?= htmlspecialchars($row['name']) ?></td>
                        <td class="px-4 py-4 text-center font-bold text-emerald-600"><?= $row['count_come'] ?></td>
                        <td class="px-4 py-4 text-center font-bold text-rose-600"><?= $row['count_absent'] ?></td>
                        <td class="px-4 py-4 text-center font-bold text-amber-600"><?= $row['count_leave'] ?></td>
                        <td class="px-4 py-4 text-center font-bold text-violet-600"><?= $row['count_skip'] ?></td>
                        <td class="px-4 py-4 text-center font-bold text-orange-600"><?= $row['count_late'] ?></td>
                        <td class="px-8 py-4 text-center">
                            <div class="flex flex-col items-center">
                                <span class="font-black text-<?= $rc ?>-600"><?= $rate ?>%</span>
                                <div class="w-16 h-1 mt-1 bg-slate-100 rounded-full overflow-hidden">
                                    <div class="h-full bg-<?= $rc ?>-500" style="width: <?= min($rate,100) ?>%"></div>
                                </div>
                            </div>
                        </td>
                        <td class="px-4 py-4 text-center">
                            <?php if ($is_ms): ?>
                                <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-xl bg-rose-600 text-white text-xs font-black shadow-sm">
                                    <i class="bi bi-x-circle-fill"></i> มส.
                                </span>
                            <?php elseif ($row_sessions > 0 && $rate < 85): ?>
                                <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-xl bg-amber-100 text-amber-800 text-xs font-black border border-amber-200">
                                    <i class="bi bi-exclamation-circle-fill"></i> เสี่ยง มส.
                                </span>
                            <?php elseif ($row_sessions > 0): ?>
                                <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-xl bg-emerald-50 text-emerald-600 text-xs font-black border border-emerald-100">
                                    <i class="bi bi-check-circle-fill"></i> ผ่าน
                                </span>
                            <?php else: ?>
                                <span class="text-slate-300 text-xs font-bold">—</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>
</div>

<script>
const totalSessions = <?= (int)$total_sessions ?>;

function applyRateFilter(threshold) {
    const rows = document.querySelectorAll('tr.report-student-row');
    let visible = 0;
    rows.forEach(r => {
        const rate = parseFloat(r.dataset.rate || '0');
        const sess = parseInt(r.dataset.sessions || '0', 10);
        const show = (threshold === null) || (sess > 0 && rate < threshold);
        r.style.display = show ? '' : 'none';
        if (show) visible++;
    });
    const counter = document.getElementById('visibleRowCount');
    if (counter) counter.textContent = visible;
}

function updateFilterButtons(activeKey) {
    document.querySelectorAll('.rate-filter-btn').forEach(btn => {
        const isActive = btn.dataset.rateBtn === String(activeKey);
        btn.className = isActive
            ? 'rate-filter-btn px-3 py-1.5 rounded-lg text-xs font-bold bg-blue-600 text-white transition'
            : 'rate-filter-btn px-3 py-1.5 rounded-lg text-xs font-bold bg-white border border-slate-200 text-slate-600 hover:bg-slate-100 transition';
    });
}

function filterByRate(threshold) {
    const customInput = document.getElementById('customRateInput');
    if (customInput) customInput.value = '';
    updateFilterButtons(threshold === null ? 'all' : threshold);
    applyRateFilter(threshold);
}

function filterByCustomRate(val) {
    const num = parseFloat(val);
    if (!val || isNaN(num)) {
        updateFilterButtons('all');
        applyRateFilter(null);
        return;
    }
    updateFilterButtons('custom');
    applyRateFilter(num);
}

function printMasOnly() {
    // ซ่อนแถวที่ไม่ใช่ มส. ชั่วคราวแล้วคืนค่าเดิมหลังพิมพ์
    const rows = document.querySelectorAll('tr.report-student-row');
    const prevDisplay = Array.from(rows).map(r => r.style.display);
    rows.forEach(r => {
        r.style.display = r.dataset.ms === '1' ? '' : 'none';
    });

    window.print();

    rows.forEach((r, i) => {
        r.style.display = prevDisplay[i];
    });
}
</script>

<?php require_once '../components/layout_end.php'; ?>
