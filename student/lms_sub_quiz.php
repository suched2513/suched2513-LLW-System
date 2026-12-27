<?php
session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/_guard.php';
require_once __DIR__ . '/../lms/_helpers.php';

$pdo   = getPdo();
$uid   = (int)$_SESSION['student_uid'];
$name  = $_SESSION['student_name'];
$class = $_SESSION['student_class'];

$quiz_id = (int)($_GET['quiz_id'] ?? $_POST['quiz_id'] ?? 0);
if (!$quiz_id || !lms_has_sub_quiz_tables($pdo)) { header('Location: /student/lms.php'); exit(); }

$qs0 = $pdo->prepare("
    SELECT q.*, s.subject_name, t.topic_name, u.unit_name
    FROM lms_sub_quizzes q
    JOIN lms_subjects s ON s.id = q.subject_id
    JOIN lms_subject_classrooms sc ON sc.subject_id = s.id
    LEFT JOIN lms_units u ON u.id = q.unit_id
    LEFT JOIN lms_topics t ON t.id = q.topic_id
    WHERE q.id=? AND sc.classroom=? AND q.status='published' AND q.deleted_at IS NULL
    LIMIT 1
");
$qs0->execute([$quiz_id, $class]);
$quiz = $qs0->fetch();
if (!$quiz) { header('Location: /student/lms.php'); exit(); }

$subject_id   = (int)$quiz['subject_id'];
$back_url     = '/student/lms_subject.php?subject_id=' . $subject_id;
$pass_score   = (int)$quiz['pass_score'];
$max_att      = (int)$quiz['max_attempts']; // 0 = unlimited
$show_answer  = ((int)$quiz['show_answer']) === 1;
$random_count = (int)$quiz['random_count'];

// Time window check
$now_ts     = time();
$open_ts    = !empty($quiz['open_at'])  ? strtotime($quiz['open_at'])  : null;
$close_ts   = !empty($quiz['close_at']) ? strtotime($quiz['close_at']) : null;
$window_set = ($open_ts || $close_ts);
$in_window  = (!$open_ts || $now_ts >= $open_ts) && (!$close_ts || $now_ts <= $close_ts);
if ($window_set && !$in_window) {
    header('Location: ' . $back_url . '&exam_closed=1'); exit();
}

// Attempt count
$ac = $pdo->prepare("SELECT COUNT(*) FROM lms_student_sub_quizzes WHERE student_uid=? AND quiz_id=?");
$ac->execute([$uid, $quiz_id]);
$attempt_count = (int)$ac->fetchColumn();

if ($max_att > 0 && $attempt_count >= $max_att) {
    header('Location: ' . $back_url); exit();
}
$attempt_no = $attempt_count + 1;
$remaining  = $max_att > 0 ? max(0, $max_att - $attempt_count) : null;

function lms_save_sub_quiz_upload(int $qid, int $uid): ?string {
    $key = 'qf_' . $qid;
    if (empty($_FILES[$key]['name']) || $_FILES[$key]['error'] !== UPLOAD_ERR_OK) return null;
    $allowed_mime = ['image/jpeg','image/png','image/gif','image/webp','application/pdf'];
    $allowed_ext  = ['jpg','jpeg','png','gif','webp','pdf'];
    $ext = strtolower(pathinfo($_FILES[$key]['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, $allowed_ext, true)) return null;
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime  = finfo_file($finfo, $_FILES[$key]['tmp_name']);
    finfo_close($finfo);
    if (!in_array($mime, $allowed_mime, true)) return null;
    if ($_FILES[$key]['size'] > 10 * 1024 * 1024) return null;
    $dir = __DIR__ . '/../lms/uploads/exam_answers/';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
        file_put_contents($dir . '.htaccess', "Options -Indexes -ExecCGI\n<FilesMatch \"\\.(php|phtml|phar|php3|php4|php5|php7)$\">\n    Require all denied\n</FilesMatch>\n");
    }
    $fname = 'subq_' . $uid . '_' . $qid . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    if (!move_uploaded_file($_FILES[$key]['tmp_name'], $dir . $fname)) return null;
    return 'lms/uploads/exam_answers/' . $fname;
}

// Handle submit
$result = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $shown_ids = array_filter(array_map('intval', explode(',', $_POST['shown_question_ids'] ?? '')));
    if (!empty($shown_ids)) {
        $ph = implode(',', array_fill(0, count($shown_ids), '?'));
        $qs = $pdo->prepare("SELECT * FROM lms_sub_quiz_questions WHERE quiz_id=? AND id IN ($ph)");
        $qs->execute(array_merge([$quiz_id], $shown_ids));
    } else {
        $qs = $pdo->prepare("SELECT * FROM lms_sub_quiz_questions WHERE quiz_id=? ORDER BY id");
        $qs->execute([$quiz_id]);
    }
    $questions_post = $qs->fetchAll();
    $score = 0; $total_auto = 0; $answers = [];
    foreach ($questions_post as $q) {
        $qtype = $q['question_type'] ?? 'choice';
        $g = lms_grade_exam_answer($q);
        if ($qtype === 'upload') {
            $g['file_path'] = lms_save_sub_quiz_upload((int)$q['id'], $uid);
        }
        if ($g['auto']) {
            $total_auto++;
            if ($g['correct']) $score++;
        }
        $answers[] = ['id' => $q['id']] + $g;
    }
    $passed = ($total_auto === 0 || $score >= $pass_score) ? 1 : 0;
    $tab_switch_count = max(0, (int)($_POST['tab_switch_count'] ?? 0));
    $pdo->prepare("INSERT INTO lms_student_sub_quizzes (quiz_id, subject_id, student_uid, score, total, passed, attempt_no, tab_switch_count) VALUES (?,?,?,?,?,?,?,?)")
        ->execute([$quiz_id, $subject_id, $uid, $score, $total_auto, $passed, $attempt_no, $tab_switch_count]);

    $can_retry = ($max_att === 0 || $attempt_no < $max_att);
    $result = [
        'score'      => $score,
        'total'      => $total_auto,
        'passed'     => $passed,
        'attempt_no' => $attempt_no,
        'can_retry'  => $can_retry,
        'answers'    => $answers,
        'questions'  => $questions_post,
    ];
}

$qsAll = $pdo->prepare("SELECT * FROM lms_sub_quiz_questions WHERE quiz_id=? ORDER BY id");
$qsAll->execute([$quiz_id]);
$all_questions = $qsAll->fetchAll();

if ($random_count > 0 && $random_count < count($all_questions)) {
    shuffle($all_questions);
    $questions = array_slice($all_questions, 0, $random_count);
} else {
    $questions = $all_questions;
}
$total_q = count($questions);

$shuffled_orders = [];
foreach ($questions as $q) {
    $order = !empty($q['choice5']) ? [1,2,3,4,5] : [1,2,3,4];
    shuffle($order);
    $shuffled_orders[$q['id']] = $order;
}
?><!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<title><?=htmlspecialchars($quiz['title'], ENT_QUOTES, 'UTF-8')?> | โรงเรียนละลมวิทยา</title>
<meta name="theme-color" content="#0D9488">
<link href="https://fonts.googleapis.com/css2?family=Prompt:wght@400;600;700;900&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
<script src="https://cdn.tailwindcss.com"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<style>
body { font-family: 'Prompt', sans-serif; }
.choice-label { cursor: pointer; transition: all .15s; }
.choice-label:has(input:checked) { background: #0D9488; color: white; border-color: #0D9488; }
.choice-label:has(input:checked) .choice-letter { background: white; color: #0D9488; }
</style>
</head>
<body class="min-h-screen bg-slate-50" style="padding-top:env(safe-area-inset-top)">

<div class="text-white px-5 pt-5 pb-6 shadow-xl" style="background:linear-gradient(135deg,#0D9488,#0F766E)">
  <div class="flex items-center gap-3 mb-1">
    <a href="<?=$back_url?>" class="w-9 h-9 bg-white/15 rounded-xl flex items-center justify-center border border-white/20 active:bg-white/25">
      <i class="bi bi-arrow-left"></i>
    </a>
    <div class="min-w-0">
      <h1 class="font-black text-lg leading-tight truncate"><?=htmlspecialchars($quiz['title'], ENT_QUOTES, 'UTF-8')?></h1>
      <p class="text-teal-100 text-xs font-bold truncate">
        <?=htmlspecialchars($quiz['subject_name'], ENT_QUOTES, 'UTF-8')?>
        <?php if (!empty($quiz['topic_name'])): ?> · <?=htmlspecialchars($quiz['topic_name'], ENT_QUOTES, 'UTF-8')?><?php endif; ?>
        · ครั้งที่ <?=$attempt_no?><?=$max_att > 0 ? " / {$max_att}" : ''?>
      </p>
    </div>
  </div>
  <?php if (!$result): ?>
  <div class="mt-4 bg-white/15 rounded-2xl px-4 py-3 flex items-center justify-between border border-white/20">
    <span class="text-sm font-bold"><?=$total_q?> ข้อ · ผ่านเกณฑ์ <?=$pass_score?> ข้อ</span>
    <span class="text-xs opacity-80"><?=$remaining !== null ? "เหลือ {$remaining} ครั้ง" : 'ทำได้ไม่จำกัดครั้ง'?></span>
  </div>
  <?php endif; ?>
</div>

<?php if ($total_q === 0): ?>
<div class="px-4 py-12 text-center text-slate-400">
  <i class="bi bi-clipboard-x text-5xl mb-3 block opacity-30"></i>
  <p class="font-bold">ยังไม่มีข้อสอบในชุดนี้</p>
</div>
<?php elseif ($result): ?>
<div class="px-4 py-5 max-w-2xl mx-auto space-y-4">
  <div class="rounded-2xl p-6 text-center shadow-sm <?=$result['passed'] ? 'border-2 border-emerald-300 bg-emerald-50' : 'border-2 border-amber-300 bg-amber-50'?>">
    <div class="text-5xl mb-3"><?=$result['passed'] ? '🎉' : '💪'?></div>
    <p class="font-black text-xl text-slate-800"><?=$result['passed'] ? 'ผ่านเกณฑ์แล้ว!' : 'บันทึกคะแนนแล้ว (ยังไม่ผ่านเกณฑ์)'?></p>
    <?php if ($result['total'] > 0): ?>
    <p class="text-4xl font-black mt-2 <?=$result['passed'] ? 'text-emerald-600' : 'text-amber-600'?>">
      <?=$result['score']?> <span class="text-lg text-slate-400 font-bold">/ <?=$result['total']?></span>
    </p>
    <p class="text-sm text-slate-500 mt-1">เกณฑ์ผ่าน <?=$pass_score?> ข้อ</p>
    <?php endif; ?>
  </div>

  <?php if ($show_answer): ?>
  <p class="text-xs font-black text-slate-400 uppercase tracking-wider px-1">เฉลย</p>
  <?php
  $ans_map = [];
  foreach ($result['answers'] as $a) $ans_map[$a['id']] = $a;
  $qtypes = lms_question_types();
  foreach ($result['questions'] as $i => $q):
    $ans = $ans_map[$q['id']] ?? null;
    $qtype = $q['question_type'] ?? 'choice';
    $is_manual = !($qtypes[$qtype]['auto'] ?? true);
    $is_correct = !$is_manual && $ans && $ans['correct'];
  ?>
  <div class="rounded-2xl border bg-white p-4 shadow-sm <?=$is_manual ? 'border-violet-200' : ($is_correct ? 'border-emerald-200' : 'border-rose-200')?>">
    <p class="text-sm font-bold text-slate-700 mb-3"><?=$i+1?>. <?=htmlspecialchars($q['question_text'], ENT_QUOTES, 'UTF-8')?>
      <?php if ($is_manual): ?>
      <span class="ml-1 px-1.5 py-0.5 bg-violet-100 text-violet-600 text-[10px] font-black rounded-full"><?=htmlspecialchars($qtypes[$qtype]['label'] ?? '', ENT_QUOTES, 'UTF-8')?></span>
      <?php endif; ?>
    </p>
    <?=lms_render_exam_result_review($q, $ans)?>
  </div>
  <?php endforeach; ?>
  <?php else: ?>
  <div class="rounded-2xl border border-slate-200 bg-slate-50 p-5 text-center">
    <i class="bi bi-eye-slash text-slate-300 text-3xl block mb-2"></i>
    <p class="text-xs text-slate-400 font-bold">ครูปิดการแสดงเฉลยสำหรับแบบทดสอบชุดนี้</p>
  </div>
  <?php endif; ?>

  <div class="flex gap-3">
    <?php if ($result['can_retry']): ?>
    <a href="/student/lms_sub_quiz.php?quiz_id=<?=$quiz_id?>" class="flex-1 flex items-center justify-center gap-2 py-3 bg-teal-600 text-white font-bold text-sm rounded-xl shadow-lg shadow-teal-200/50">
      <i class="bi bi-arrow-clockwise"></i> ทำใหม่อีกครั้ง
    </a>
    <?php endif; ?>
    <a href="<?=$back_url?>" class="flex-1 flex items-center justify-center gap-2 py-3 bg-slate-700 text-white font-bold text-sm rounded-xl shadow-lg">
      <i class="bi bi-arrow-left"></i> กลับหน้าบทเรียน
    </a>
  </div>
</div>
<?php else: ?>
<form method="POST" id="examForm" class="px-4 py-5 max-w-2xl mx-auto space-y-4 pb-24" enctype="multipart/form-data">
  <input type="hidden" name="quiz_id" value="<?=$quiz_id?>">
  <input type="hidden" name="tab_switch_count" id="tab_switch_count" value="0">
  <input type="hidden" name="shown_question_ids" value="<?=implode(',', array_column($questions, 'id'))?>">
  <?php if (!empty($quiz['description'])): ?>
  <div class="rounded-2xl bg-teal-50 border border-teal-100 px-4 py-3 text-xs text-teal-800">
    <i class="bi bi-info-circle-fill mr-1"></i><?=nl2br(htmlspecialchars($quiz['description'], ENT_QUOTES, 'UTF-8'))?>
  </div>
  <?php endif; ?>
  <?php $qtypes = lms_question_types(); foreach ($questions as $i => $q): $qtype = $q['question_type'] ?? 'choice'; ?>
  <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
    <p class="text-sm font-bold text-slate-800 mb-1 leading-snug">
      <span class="text-teal-600 font-black mr-1"><?=$i+1?>.</span>
      <?=htmlspecialchars($q['question_text'], ENT_QUOTES, 'UTF-8')?>
      <?php if (!($qtypes[$qtype]['auto'] ?? true)): ?>
      <span class="ml-1 px-1.5 py-0.5 bg-violet-100 text-violet-600 text-[10px] font-black rounded-full"><?=htmlspecialchars($qtypes[$qtype]['label'] ?? '', ENT_QUOTES, 'UTF-8')?></span>
      <?php endif; ?>
    </p>
    <?php if (!empty($q['question_img'])): ?>
    <img src="/uploads/lms/questions/<?=htmlspecialchars($q['question_img'], ENT_QUOTES, 'UTF-8')?>" class="rounded-xl w-full max-h-48 object-contain my-3 bg-slate-50">
    <?php endif; ?>
    <?=lms_render_exam_question_input($q, $shuffled_orders[$q['id']] ?? [1,2,3,4])?>
  </div>
  <?php endforeach; ?>

  <div class="fixed bottom-0 inset-x-0 bg-white/95 backdrop-blur border-t border-slate-200 p-4 z-30">
    <div class="max-w-2xl mx-auto">
      <button type="button" onclick="confirmSubmit()" class="w-full py-3.5 bg-teal-600 text-white font-black text-sm rounded-2xl shadow-lg shadow-teal-200 active:scale-95 transition-transform">
        <i class="bi bi-send-fill mr-1.5"></i> ส่งคำตอบ (<?=$total_q?> ข้อ)
      </button>
    </div>
  </div>
</form>

<script>
let tabSwitches = 0;
document.addEventListener('visibilitychange', () => {
  if (document.hidden) {
    tabSwitches++;
    const el = document.getElementById('tab_switch_count');
    if (el) el.value = tabSwitches;
  }
});

function confirmSubmit() {
  Swal.fire({
    icon: 'question',
    title: 'ยืนยันส่งคำตอบ?',
    text: 'ตรวจสอบคำตอบให้เรียบร้อยก่อนกดส่ง',
    showCancelButton: true,
    confirmButtonColor: '#0D9488',
    cancelButtonText: 'ตรวจอีกครั้ง',
    confirmButtonText: 'ส่งคำตอบ'
  }).then(r => {
    if (r.isConfirmed) document.getElementById('examForm').submit();
  });
}
</script>
<?php endif; ?>
</body>
</html>
