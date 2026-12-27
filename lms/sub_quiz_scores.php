<?php
session_start();
require_once __DIR__ . '/../config.php';
if (!isset($_SESSION['llw_role'])) { header('Location: ' . $base_path . '/login.php'); exit(); }
if (!in_array($_SESSION['llw_role'], ['super_admin','att_teacher'])) { header('Location: ' . $base_path . '/login.php'); exit(); }
require_once __DIR__ . '/_helpers.php';

$pdo        = getPdo();
$is_admin   = $_SESSION['llw_role'] === 'super_admin';
$teacher_id = (int)($_SESSION['teacher_id'] ?? 0);

$quiz_id = (int)($_GET['quiz_id'] ?? 0);
$quiz    = lms_get_owned_sub_quiz($pdo, $quiz_id, $is_admin, $teacher_id);
if (!$quiz) { header('Location: subjects.php'); exit(); }
$subject_id = (int)$quiz['subject_id'];

$sel_class = trim($_GET['class'] ?? '');
$cs = $pdo->prepare("SELECT classroom FROM lms_subject_classrooms WHERE subject_id=? ORDER BY classroom");
$cs->execute([$subject_id]);
$classrooms = $cs->fetchAll(PDO::FETCH_COLUMN);

$pass_score = (int)$quiz['pass_score'];

$students = [];
if (!empty($classrooms)) {
    $use_classes = ($sel_class !== '' && in_array($sel_class, $classrooms, true)) ? [$sel_class] : $classrooms;
    $ph = implode(',', array_fill(0, count($use_classes), '?'));
    $q = $pdo->prepare("
        SELECT id, student_id, name AS student_name, classroom
        FROM att_students
        WHERE classroom IN ($ph) AND status='active' AND student_id REGEXP '^[0-9]+$'
        ORDER BY classroom, student_id
    ");
    $q->execute($use_classes);
    $students = $q->fetchAll();
}

$rows = [];
if (!empty($students)) {
    $stu_ids = array_column($students, 'id');
    $ph = implode(',', array_fill(0, count($stu_ids), '?'));
    $at = $pdo->prepare("SELECT * FROM lms_student_sub_quizzes WHERE quiz_id=? AND student_uid IN ($ph) ORDER BY student_uid, attempt_no");
    $at->execute(array_merge([$quiz_id], $stu_ids));
    $by_uid = [];
    foreach ($at->fetchAll() as $a) {
        $by_uid[$a['student_uid']][] = $a;
    }
    foreach ($students as $s) {
        $attempts = $by_uid[$s['id']] ?? [];
        $best = null;
        foreach ($attempts as $a) {
            if ($best === null || (int)$a['score'] > (int)$best['score']) $best = $a;
        }
        $best_passed = $best ? (((int)$best['total'] === 0 || (int)$best['score'] >= $pass_score) ? 1 : 0) : null;
        $rows[] = ['student' => $s, 'attempts' => $attempts, 'best' => $best, 'best_passed' => $best_passed];
    }
}

// Export CSV
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $safe = preg_replace('/[^\p{L}\p{N}\p{M}\-_.]/u', '_', $quiz['title']);
    $filename = "คะแนนแบบทดสอบย่อย_{$safe}_" . ($sel_class !== '' ? $sel_class . '_' : '') . date('Ymd') . ".csv";
    header('Content-Type: text/csv; charset=utf-8');
    header("Content-Disposition: attachment; filename=\"$filename\"");
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['รหัส', 'ชื่อ-สกุล', 'ห้อง', 'จำนวนครั้งที่ทำ', 'คะแนนสูงสุด', 'คะแนนเต็ม', 'สถานะ']);
    foreach ($rows as $r) {
        $s = $r['student'];
        fputcsv($out, [
            $s['student_id'],
            $s['student_name'],
            $s['classroom'],
            count($r['attempts']),
            $r['best'] ? $r['best']['score'] : '',
            $r['best'] ? $r['best']['total'] : '',
            $r['best_passed'] === 1 ? 'ผ่าน' : ($r['best_passed'] === 0 ? 'ไม่ผ่าน' : 'ยังไม่ทำ'),
        ]);
    }
    fclose($out); exit();
}

$taken_total  = count(array_filter($rows, fn($r) => $r['best'] !== null));
$passed_total = count(array_filter($rows, fn($r) => $r['best_passed'] === 1));

$pageTitle    = 'คะแนนแบบทดสอบย่อย';
$pageSubtitle = htmlspecialchars($quiz['title'], ENT_QUOTES, 'UTF-8');
$activeSystem = 'lms';
require_once __DIR__ . '/../components/layout_start.php';
?>

<div class="flex flex-wrap items-center justify-between gap-4 mb-6">
  <div class="flex items-center gap-3">
    <div class="w-10 h-10 rounded-xl flex items-center justify-center shadow-lg bg-gradient-to-br from-indigo-500 to-violet-600">
      <i class="fas fa-chart-bar text-white"></i>
    </div>
    <div>
      <a href="<?=$base_path?>/lms/sub_quizzes.php?subject_id=<?=$subject_id?>" class="inline-flex items-center gap-2 px-4 py-2.5 min-h-[44px] rounded-2xl bg-white border border-slate-200 text-slate-600 text-sm font-bold shadow-sm hover:bg-slate-50 hover:text-slate-800 hover:shadow-md transition-all mb-3">
        <i class="fas fa-arrow-left mr-1"></i>รายการแบบทดสอบย่อย
      </a>
      <h2 class="text-lg font-black text-slate-800"><?=htmlspecialchars($quiz['title'], ENT_QUOTES, 'UTF-8')?></h2>
      <p class="text-xs text-slate-400">ทำแล้ว <?=$taken_total?> / <?=count($rows)?> คน · ผ่าน <?=$passed_total?> คน (เกณฑ์ &ge; <?=$pass_score?> ข้อ)</p>
    </div>
  </div>
  <div class="flex gap-2 flex-wrap items-center">
    <form method="GET" class="flex items-center gap-2">
      <input type="hidden" name="quiz_id" value="<?=$quiz_id?>">
      <select name="class" onchange="this.form.submit()" class="border border-slate-200 bg-white rounded-xl px-3 py-2 text-xs font-bold text-slate-600">
        <option value="">ทุกห้อง (<?=count($classrooms)?>)</option>
        <?php foreach ($classrooms as $cl): ?>
        <option value="<?=htmlspecialchars($cl, ENT_QUOTES, 'UTF-8')?>" <?=$sel_class === $cl ? 'selected' : ''?>><?=htmlspecialchars($cl, ENT_QUOTES, 'UTF-8')?></option>
        <?php endforeach; ?>
      </select>
    </form>
    <a href="sub_quiz_questions.php?quiz_id=<?=$quiz_id?>" class="px-3 py-2 bg-teal-100 text-teal-700 text-xs font-bold rounded-xl hover:bg-teal-200 transition-all">
      <i class="fas fa-edit mr-1"></i>จัดการข้อสอบ
    </a>
    <a href="sub_quiz_scores.php?quiz_id=<?=$quiz_id?>&class=<?=urlencode($sel_class)?>&export=csv" class="px-3 py-2 bg-emerald-600 text-white text-xs font-bold rounded-xl shadow-md shadow-emerald-200 hover:bg-emerald-700 transition-all">
      <i class="fas fa-file-csv mr-1"></i>Export CSV
    </a>
  </div>
</div>

<div class="bg-white rounded-2xl shadow-xl shadow-slate-100/50 border border-slate-100 overflow-hidden">
  <div class="overflow-x-auto">
    <table class="w-full text-sm">
      <thead class="bg-slate-50 text-xs text-slate-400 font-black uppercase tracking-wider">
        <tr>
          <th class="px-4 py-3 text-center w-24">รหัส</th>
          <th class="px-4 py-3 text-left">ชื่อ-สกุล</th>
          <th class="px-4 py-3 text-center w-24">ห้อง</th>
          <th class="px-4 py-3 text-center w-24">ทำ (ครั้ง)</th>
          <th class="px-4 py-3 text-center w-32">คะแนนสูงสุด</th>
          <th class="px-4 py-3 text-center w-28">สถานะ</th>
        </tr>
      </thead>
      <tbody class="divide-y divide-slate-50">
        <?php if (empty($rows)): ?>
        <tr><td colspan="6" class="py-12 text-center text-slate-300 text-xs">ไม่พบรายชื่อนักเรียนในวิชานี้</td></tr>
        <?php endif; ?>
        <?php foreach ($rows as $r):
          $s = $r['student'];
          $b = $r['best'];
          $max_tab = 0;
          foreach ($r['attempts'] as $att) $max_tab = max($max_tab, (int)($att['tab_switch_count'] ?? 0));
        ?>
        <tr class="hover:bg-slate-50/50">
          <td class="px-4 py-3 text-center font-mono text-xs text-slate-500"><?=htmlspecialchars($s['student_id'], ENT_QUOTES, 'UTF-8')?></td>
          <td class="px-4 py-3 font-medium text-slate-700 text-xs">
            <?=htmlspecialchars($s['student_name'], ENT_QUOTES, 'UTF-8')?>
            <?php if ($max_tab > 0): ?>
            <span class="ml-1.5 px-1.5 py-0.5 bg-amber-50 text-amber-700 rounded text-[10px] font-bold" title="จำนวนครั้งที่สลับแท็บ"><i class="fas fa-exclamation-triangle mr-0.5"></i>สลับแท็บ <?=$max_tab?></span>
            <?php endif; ?>
          </td>
          <td class="px-4 py-3 text-center text-xs text-slate-500"><?=htmlspecialchars($s['classroom'], ENT_QUOTES, 'UTF-8')?></td>
          <td class="px-4 py-3 text-center text-xs text-slate-500"><?=count($r['attempts'])?></td>
          <td class="px-4 py-3 text-center font-black text-xs <?=$b ? 'text-slate-800' : 'text-slate-300'?>">
            <?=$b ? ((int)$b['score'].' / '.(int)$b['total']) : '—'?>
          </td>
          <td class="px-4 py-3 text-center">
            <?php if ($r['best_passed'] === 1): ?>
            <span class="px-2.5 py-1 bg-emerald-50 text-emerald-700 text-[11px] font-black rounded-full">ผ่าน</span>
            <?php elseif ($r['best_passed'] === 0): ?>
            <span class="px-2.5 py-1 bg-rose-50 text-rose-600 text-[11px] font-black rounded-full">ไม่ผ่าน</span>
            <?php else: ?>
            <span class="px-2.5 py-1 bg-slate-100 text-slate-400 text-[11px] font-bold rounded-full">ยังไม่ทำ</span>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php require_once __DIR__ . '/../components/layout_end.php'; ?>
