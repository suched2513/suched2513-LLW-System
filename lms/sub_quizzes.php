<?php
session_start();
require_once __DIR__ . '/../config.php';
if (!isset($_SESSION['llw_role'])) { header('Location: ' . $base_path . '/login.php'); exit(); }
if (!in_array($_SESSION['llw_role'], ['super_admin','att_teacher'])) { header('Location: ' . $base_path . '/login.php'); exit(); }
require_once __DIR__ . '/_helpers.php';

$pdo        = getPdo();
$is_admin   = $_SESSION['llw_role'] === 'super_admin';
$teacher_id = (int)($_SESSION['teacher_id'] ?? 0);
$msg = '';

$subject_id = (int)($_GET['subject_id'] ?? $_POST['subject_id'] ?? 0);
if (!$subject_id) { header('Location: subjects.php'); exit(); }
$subject = lms_get_owned_subject($pdo, $subject_id, $is_admin, $teacher_id);
if (!$subject) { header('Location: subjects.php'); exit(); }

$preselect_topic_id = (int)($_GET['topic_id'] ?? 0);
$tables_ready = lms_has_sub_quiz_tables($pdo);

// Load units and topics of this subject for linking dropdown
$uStmt = $pdo->prepare("SELECT id, order_no, unit_name FROM lms_units WHERE subject_id=? AND deleted_at IS NULL ORDER BY order_no, id");
$uStmt->execute([$subject_id]);
$units = $uStmt->fetchAll();

$tStmt = $pdo->prepare("
    SELECT t.id, t.unit_id, t.order_no, t.topic_name, u.unit_name, u.order_no AS unit_order
    FROM lms_topics t
    JOIN lms_units u ON u.id = t.unit_id
    WHERE u.subject_id=? AND t.deleted_at IS NULL AND u.deleted_at IS NULL
    ORDER BY u.order_no, t.order_no, t.id
");
$tStmt->execute([$subject_id]);
$topics = $tStmt->fetchAll();
$topic_to_unit = [];
foreach ($topics as $tp) {
    $topic_to_unit[(int)$tp['id']] = (int)$tp['unit_id'];
}
$valid_unit_ids = array_map(fn($u) => (int)$u['id'], $units);

if ($tables_ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'add' || $action === 'edit') {
            $title        = trim($_POST['title'] ?? '');
            $description  = trim($_POST['description'] ?? '') ?: null;
            $link_val     = trim($_POST['link_target'] ?? '');
            $unit_id      = null;
            $topic_id     = null;
            if (str_starts_with($link_val, 'topic:')) {
                $tid = (int)substr($link_val, 6);
                if (isset($topic_to_unit[$tid])) {
                    $topic_id = $tid;
                    $unit_id  = $topic_to_unit[$tid];
                }
            } elseif (str_starts_with($link_val, 'unit:')) {
                $uid_sel = (int)substr($link_val, 5);
                if (in_array($uid_sel, $valid_unit_ids, true)) {
                    $unit_id = $uid_sel;
                }
            }

            $pass_score   = max(0, (int)($_POST['pass_score'] ?? 1));
            $max_attempts = max(0, (int)($_POST['max_attempts'] ?? 3));
            $random_count = max(0, (int)($_POST['random_count'] ?? 0));
            $show_answer  = isset($_POST['show_answer']) ? 1 : 0;
            $status       = ($_POST['status'] ?? 'published') === 'draft' ? 'draft' : 'published';
            $order_no     = max(1, (int)($_POST['order_no'] ?? 1));
            $open_raw     = trim($_POST['open_at'] ?? '');
            $close_raw    = trim($_POST['close_at'] ?? '');
            $open_at      = $open_raw  ? date('Y-m-d H:i:s', strtotime($open_raw))  : null;
            $close_at     = $close_raw ? date('Y-m-d H:i:s', strtotime($close_raw)) : null;

            if (!$title) throw new Exception('กรุณาระบุชื่อแบบทดสอบย่อย');
            if ($open_at && $close_at && $close_at <= $open_at) throw new Exception('เวลาปิดสอบต้องหลังเวลาเปิดสอบเสมอ');

            if ($action === 'add') {
                $pdo->prepare("
                    INSERT INTO lms_sub_quizzes (subject_id, unit_id, topic_id, title, description, pass_score, max_attempts, random_count, show_answer, open_at, close_at, status, order_no)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)
                ")->execute([$subject_id, $unit_id, $topic_id, $title, $description, $pass_score, $max_attempts, $random_count, $show_answer, $open_at, $close_at, $status, $order_no]);
                $new_id = (int)$pdo->lastInsertId();
                header('Location: sub_quiz_questions.php?quiz_id='.$new_id.'&msg='.urlencode('success:สร้างแบบทดสอบย่อยสำเร็จ — เพิ่มข้อสอบได้เลย'));
                exit();
            } else {
                $qid = (int)($_POST['id'] ?? 0);
                if (!lms_get_owned_sub_quiz($pdo, $qid, $is_admin, $teacher_id)) throw new Exception('ไม่พบแบบทดสอบย่อย');
                $pdo->prepare("
                    UPDATE lms_sub_quizzes
                    SET unit_id=?, topic_id=?, title=?, description=?, pass_score=?, max_attempts=?, random_count=?, show_answer=?, open_at=?, close_at=?, status=?, order_no=?
                    WHERE id=? AND subject_id=?
                ")->execute([$unit_id, $topic_id, $title, $description, $pass_score, $max_attempts, $random_count, $show_answer, $open_at, $close_at, $status, $order_no, $qid, $subject_id]);
                $msg = 'success:บันทึกการแก้ไขสำเร็จ';
            }
        } elseif ($action === 'toggle_status') {
            $qid = (int)($_POST['id'] ?? 0);
            $q = lms_get_owned_sub_quiz($pdo, $qid, $is_admin, $teacher_id);
            if ($q) {
                $next = $q['status'] === 'published' ? 'draft' : 'published';
                $pdo->prepare("UPDATE lms_sub_quizzes SET status=? WHERE id=? AND subject_id=?")->execute([$next, $qid, $subject_id]);
                $msg = $next === 'published' ? 'success:เปิดใช้งานแบบทดสอบย่อยแล้ว' : 'success:ซ่อนแบบทดสอบย่อย (ฉบับร่าง) แล้ว';
            }
        } elseif ($action === 'delete') {
            $qid = (int)($_POST['id'] ?? 0);
            if (lms_get_owned_sub_quiz($pdo, $qid, $is_admin, $teacher_id)) {
                $pdo->prepare("UPDATE lms_sub_quizzes SET deleted_at=NOW() WHERE id=? AND subject_id=?")->execute([$qid, $subject_id]);
                $msg = 'success:ลบแบบทดสอบย่อยสำเร็จ';
            }
        }
    } catch (Exception $e) {
        $msg = 'error:' . $e->getMessage();
    }
    header('Location: sub_quizzes.php?subject_id='.$subject_id.'&msg='.urlencode($msg)); exit();
}

if (isset($_GET['msg'])) $msg = $_GET['msg'];

$quizzes = [];
if ($tables_ready) {
    $qStmt = $pdo->prepare("
        SELECT q.*,
               u.unit_name, u.order_no AS unit_order,
               t.topic_name, t.order_no AS topic_order,
               (SELECT COUNT(*) FROM lms_sub_quiz_questions qq WHERE qq.quiz_id = q.id) AS q_count,
               (SELECT COUNT(DISTINCT sq.student_uid) FROM lms_student_sub_quizzes sq WHERE sq.quiz_id = q.id) AS taken_count,
               (SELECT COUNT(DISTINCT sq.student_uid) FROM lms_student_sub_quizzes sq WHERE sq.quiz_id = q.id AND sq.passed = 1) AS passed_count
        FROM lms_sub_quizzes q
        LEFT JOIN lms_units u ON u.id = q.unit_id
        LEFT JOIN lms_topics t ON t.id = q.topic_id
        WHERE q.subject_id=? AND q.deleted_at IS NULL
        ORDER BY q.order_no, q.id
    ");
    $qStmt->execute([$subject_id]);
    $quizzes = $qStmt->fetchAll();
}

$next_order = count($quizzes) + 1;

$pageTitle    = 'แบบทดสอบย่อยรายเรื่อง';
$pageSubtitle = htmlspecialchars($subject['subject_name'], ENT_QUOTES, 'UTF-8');
$activeSystem = 'lms';
require_once __DIR__ . '/../components/layout_start.php';
?>

<?php if ($msg): ?>
<script>document.addEventListener('DOMContentLoaded',()=>{
  const p='<?=addslashes($msg)?>'.split(':');
  Swal.fire({icon:p[0]==='success'?'success':'error',title:p[0]==='success'?'สำเร็จ':'ผิดพลาด',text:p[1],confirmButtonColor:'#7C3AED',timer:p[0]==='success'?2000:undefined,showConfirmButton:p[0]!=='success'});
});</script>
<?php endif; ?>

<div class="flex flex-wrap items-center justify-between gap-4 mb-6">
  <div class="flex items-center gap-3">
    <div class="w-10 h-10 rounded-xl flex items-center justify-center shadow-lg bg-gradient-to-br from-teal-500 to-emerald-600">
      <i class="fas fa-tasks text-white"></i>
    </div>
    <div>
      <a href="<?=$base_path?>/lms/subject_dashboard.php?subject_id=<?=$subject_id?>&tab=exam" class="inline-flex items-center gap-2 px-4 py-2.5 min-h-[44px] rounded-2xl bg-white border border-slate-200 text-slate-600 text-sm font-bold shadow-sm hover:bg-slate-50 hover:text-slate-800 hover:shadow-md transition-all mb-3">
        <i class="fas fa-arrow-left mr-1"></i>กลับหน้าข้อสอบรายวิชา
      </a>
      <h2 class="text-lg font-black text-slate-800">แบบทดสอบย่อยรายเรื่อง</h2>
      <p class="text-xs text-slate-400"><?=count($quizzes)?> ชุด · <?=htmlspecialchars($subject['subject_name'], ENT_QUOTES, 'UTF-8')?></p>
    </div>
  </div>
  <?php if ($tables_ready): ?>
  <button type="button" onclick="openAddQuizModal()" class="px-4 py-2.5 bg-teal-600 text-white text-xs font-bold rounded-xl shadow-lg shadow-teal-200 hover:bg-teal-700 transition-all">
    <i class="fas fa-plus mr-1.5"></i> สร้างแบบทดสอบย่อยใหม่
  </button>
  <?php endif; ?>
</div>

<?php if (!$tables_ready): ?>
<div class="bg-amber-50 border border-amber-200 rounded-2xl p-6 text-amber-800 text-sm">
  <p class="font-bold mb-1"><i class="fas fa-database mr-1.5"></i>ยังไม่ได้รัน Migration ตารางแบบทดสอบย่อย</p>
  <p class="text-xs text-amber-700">กรุณารัน <code>php database/migrate.php</code> บนเซิร์ฟเวอร์เพื่อสร้างตาราง <code>lms_sub_quizzes</code> ก่อนใช้งาน</p>
</div>
<?php elseif (empty($quizzes)): ?>
<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-14 text-center">
  <div class="w-16 h-16 rounded-2xl bg-teal-50 text-teal-500 flex items-center justify-center mx-auto mb-4 text-2xl">
    <i class="fas fa-tasks"></i>
  </div>
  <h3 class="font-black text-slate-700 mb-1">ยังไม่มีแบบทดสอบย่อยในวิชานี้</h3>
  <p class="text-xs text-slate-400 mb-5">สร้างแบบทดสอบย่อยกี่ชุดก็ได้ จะผูกกับเรื่องย่อย หน่วยการเรียนรู้ หรือเป็นชุดเก็บคะแนนอิสระก็ได้</p>
  <button type="button" onclick="openAddQuizModal()" class="px-5 py-2.5 bg-teal-600 text-white text-xs font-bold rounded-xl shadow-lg shadow-teal-200 hover:bg-teal-700 transition-all">
    <i class="fas fa-plus mr-1.5"></i> สร้างแบบทดสอบย่อยชุดแรก
  </button>
</div>
<?php else: ?>
<div class="grid grid-cols-1 md:grid-cols-2 gap-4">
  <?php foreach ($quizzes as $q):
    $is_pub = ($q['status'] === 'published');
    $now = time();
    $open_ts = !empty($q['open_at']) ? strtotime($q['open_at']) : null;
    $close_ts = !empty($q['close_at']) ? strtotime($q['close_at']) : null;
    $in_win = (!$open_ts || $now >= $open_ts) && (!$close_ts || $now <= $close_ts);
  ?>
  <div class="bg-white rounded-2xl border border-slate-100 shadow-sm hover:shadow-md transition-all p-5 flex flex-col justify-between gap-4">
    <div>
      <div class="flex items-start justify-between gap-2 mb-2">
        <div class="min-w-0">
          <div class="flex items-center gap-2 flex-wrap mb-1">
            <span class="px-2 py-0.5 rounded-full text-[10px] font-black <?=$is_pub ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500'?>">
              <?=$is_pub ? 'เปิดใช้งาน' : 'ฉบับร่าง'?>
            </span>
            <?php if (!empty($q['topic_name'])): ?>
            <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-violet-50 text-violet-700">
              <i class="fas fa-book-open mr-1"></i>เรื่อง: <?=htmlspecialchars($q['topic_name'], ENT_QUOTES, 'UTF-8')?>
            </span>
            <?php elseif (!empty($q['unit_name'])): ?>
            <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-blue-50 text-blue-700">
              <i class="fas fa-layer-group mr-1"></i>หน่วย: <?=htmlspecialchars($q['unit_name'], ENT_QUOTES, 'UTF-8')?>
            </span>
            <?php else: ?>
            <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-teal-50 text-teal-700">
              <i class="fas fa-star mr-1"></i>ชุดอิสระในรายวิชา
            </span>
            <?php endif; ?>
          </div>
          <h3 class="font-black text-slate-800 text-sm"><?=htmlspecialchars($q['title'], ENT_QUOTES, 'UTF-8')?></h3>
          <?php if (!empty($q['description'])): ?>
          <p class="text-xs text-slate-400 mt-0.5 line-clamp-2"><?=htmlspecialchars($q['description'], ENT_QUOTES, 'UTF-8')?></p>
          <?php endif; ?>
        </div>
        <span class="text-xs font-black text-slate-300">#<?=(int)$q['order_no']?></span>
      </div>

      <div class="flex flex-wrap gap-2 mt-3 text-[11px] text-slate-500">
        <span class="px-2.5 py-1 rounded-lg bg-slate-50 border border-slate-100 font-bold">
          <i class="fas fa-list-ol text-teal-600 mr-1"></i><?=(int)$q['q_count']?> ข้อ
          <?=(int)$q['random_count'] > 0 ? '(สุ่ม '.(int)$q['random_count'].')' : ''?>
        </span>
        <span class="px-2.5 py-1 rounded-lg bg-slate-50 border border-slate-100">
          ผ่าน &ge; <?=(int)$q['pass_score']?> · <?=(int)$q['max_attempts'] === 0 ? 'ไม่จำกัดครั้ง' : (int)$q['max_attempts'].' ครั้ง'?>
        </span>
        <span class="px-2.5 py-1 rounded-lg bg-slate-50 border border-slate-100">
          <i class="fas fa-user-check text-emerald-600 mr-1"></i>ทำแล้ว <?=(int)$q['taken_count']?> คน (ผ่าน <?=(int)$q['passed_count']?>)
        </span>
        <?php if ($open_ts || $close_ts): ?>
        <span class="px-2.5 py-1 rounded-lg <?=$in_win ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-600'?> font-bold">
          <i class="fas fa-clock mr-1"></i><?=$in_win ? 'อยู่ในเวลาสอบ' : 'นอกเวลาสอบ'?>
        </span>
        <?php endif; ?>
      </div>
    </div>

    <div class="flex flex-wrap items-center justify-between gap-2 pt-3 border-t border-slate-100">
      <div class="flex gap-2 flex-wrap">
        <a href="sub_quiz_questions.php?quiz_id=<?=(int)$q['id']?>" class="px-3 py-1.5 bg-teal-600 text-white text-xs font-bold rounded-lg hover:bg-teal-700 transition-all">
          <i class="fas fa-edit mr-1"></i>จัดการข้อสอบ (<?=(int)$q['q_count']?>)
        </a>
        <a href="sub_quiz_scores.php?quiz_id=<?=(int)$q['id']?>" class="px-3 py-1.5 bg-indigo-50 text-indigo-700 text-xs font-bold rounded-lg hover:bg-indigo-100 transition-all">
          <i class="fas fa-chart-bar mr-1"></i>ดูคะแนน
        </a>
      </div>
      <div class="flex gap-1.5">
        <form method="POST" class="inline">
          <input type="hidden" name="action" value="toggle_status">
          <input type="hidden" name="subject_id" value="<?=$subject_id?>">
          <input type="hidden" name="id" value="<?=(int)$q['id']?>">
          <button type="submit" title="<?=$is_pub ? 'ซ่อนเป็นฉบับร่าง' : 'เปิดใช้งาน'?>" class="px-2.5 py-1.5 bg-slate-100 text-slate-600 text-xs font-bold rounded-lg hover:bg-slate-200 transition-all">
            <i class="fas <?=$is_pub ? 'fa-eye-slash' : 'fa-eye'?>"></i>
          </button>
        </form>
        <button type="button" onclick='openEditQuizModal(<?=htmlspecialchars(json_encode($q, JSON_UNESCAPED_UNICODE), ENT_QUOTES, "UTF-8")?>)' class="px-2.5 py-1.5 bg-amber-400 text-white text-xs font-bold rounded-lg hover:bg-amber-500 transition-all" title="ตั้งค่า/แก้ไข">
          <i class="fas fa-cog"></i>
        </button>
        <form method="POST" class="inline" onsubmit="return confirm('ลบแบบทดสอบย่อยนี้?')">
          <input type="hidden" name="action" value="delete">
          <input type="hidden" name="subject_id" value="<?=$subject_id?>">
          <input type="hidden" name="id" value="<?=(int)$q['id']?>">
          <button type="submit" class="px-2.5 py-1.5 bg-rose-500 text-white text-xs font-bold rounded-lg hover:bg-rose-600 transition-all" title="ลบ">
            <i class="fas fa-trash"></i>
          </button>
        </form>
      </div>
    </div>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- Create / Edit Sub-Quiz Modal -->
<div id="quizModal" class="fixed inset-0 z-50 hidden items-center justify-center p-4" style="background:rgba(0,0,0,0.45)">
  <div class="bg-white rounded-2xl shadow-2xl w-full max-w-xl max-h-[90vh] overflow-y-auto">
    <div class="flex items-center justify-between px-6 py-4 border-b border-slate-100 sticky top-0 bg-white z-10">
      <h3 id="quizModalTitle" class="font-black text-slate-800"><i class="fas fa-tasks mr-2 text-teal-600"></i>สร้างแบบทดสอบย่อยใหม่</h3>
      <button type="button" onclick="closeModal('quizModal')" class="text-slate-400 hover:text-slate-600"><i class="fas fa-times text-lg"></i></button>
    </div>
    <form method="POST" class="p-6 space-y-4">
      <input type="hidden" name="action" id="qm_action" value="add">
      <input type="hidden" name="subject_id" value="<?=$subject_id?>">
      <input type="hidden" name="id" id="qm_id" value="0">

      <div>
        <label class="block text-xs font-black text-slate-500 mb-1">ชื่อแบบทดสอบย่อย <span class="text-rose-500">*</span></label>
        <input type="text" name="title" id="qm_title" required placeholder="เช่น แบบทดสอบย่อยที่ 1 เรื่องระบบย่อยอาหาร"
          class="w-full border border-slate-200 rounded-xl px-3 py-2 text-sm focus:ring-2 focus:ring-teal-400 outline-none">
      </div>

      <div>
        <label class="block text-xs font-black text-slate-500 mb-1">คำอธิบาย / คำชี้แจง <span class="font-normal text-slate-400">(ไม่บังคับ)</span></label>
        <textarea name="description" id="qm_desc" rows="2" placeholder="รายละเอียดเพิ่มเติมสำหรับนักเรียน..."
          class="w-full border border-slate-200 rounded-xl px-3 py-2 text-sm focus:ring-2 focus:ring-teal-400 outline-none resize-none"></textarea>
      </div>

      <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
        <div class="sm:col-span-2">
          <label class="block text-xs font-black text-slate-500 mb-1">ผูกกับเรื่องย่อย / หน่วยการเรียนรู้</label>
          <select name="link_target" id="qm_link" class="w-full border border-slate-200 rounded-xl px-3 py-2 text-sm focus:ring-2 focus:ring-teal-400 outline-none">
            <option value="">— แบบทดสอบย่อยอิสระ (ในรายวิชานี้) —</option>
            <?php if (!empty($topics)): ?>
            <optgroup label="ผูกกับเรื่องย่อย (แสดงท้ายเนื้อหาเรื่องนั้น)">
              <?php foreach ($topics as $tp): ?>
              <option value="topic:<?=(int)$tp['id']?>">หน่วย <?=(int)$tp['unit_order']?> · เรื่อง: <?=htmlspecialchars($tp['topic_name'], ENT_QUOTES, 'UTF-8')?></option>
              <?php endforeach; ?>
            </optgroup>
            <?php endif; ?>
            <?php if (!empty($units)): ?>
            <optgroup label="ผูกกับหน่วยการเรียนรู้">
              <?php foreach ($units as $un): ?>
              <option value="unit:<?=(int)$un['id']?>">หน่วย <?=(int)$un['order_no']?>: <?=htmlspecialchars($un['unit_name'], ENT_QUOTES, 'UTF-8')?></option>
              <?php endforeach; ?>
            </optgroup>
            <?php endif; ?>
          </select>
        </div>
        <div>
          <label class="block text-xs font-black text-slate-500 mb-1">ลำดับที่</label>
          <input type="number" name="order_no" id="qm_order" min="1" value="<?=$next_order?>"
            class="w-full border border-slate-200 rounded-xl px-3 py-2 text-sm text-center font-bold focus:ring-2 focus:ring-teal-400 outline-none">
        </div>
      </div>

      <div class="grid grid-cols-3 gap-3 bg-slate-50 p-3.5 rounded-xl border border-slate-100">
        <div>
          <label class="block text-[11px] font-black text-slate-500 mb-1">เกณฑ์ผ่าน (ข้อ)</label>
          <input type="number" name="pass_score" id="qm_pass" min="0" value="3"
            class="w-full bg-white border border-slate-200 rounded-xl px-2 py-1.5 text-sm text-center font-bold">
        </div>
        <div>
          <label class="block text-[11px] font-black text-slate-500 mb-1">สอบได้ (0=ไม่จำกัด)</label>
          <input type="number" name="max_attempts" id="qm_max_att" min="0" value="3"
            class="w-full bg-white border border-slate-200 rounded-xl px-2 py-1.5 text-sm text-center font-bold">
        </div>
        <div>
          <label class="block text-[11px] font-black text-slate-500 mb-1">สุ่มข้อ (0=ทั้งหมด)</label>
          <input type="number" name="random_count" id="qm_random" min="0" value="0"
            class="w-full bg-white border border-slate-200 rounded-xl px-2 py-1.5 text-sm text-center font-bold">
        </div>
      </div>

      <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
        <div>
          <label class="block text-xs font-black text-slate-500 mb-1">เปิดสอบ <span class="font-normal text-slate-400">(เว้นว่าง=เปิดตลอด)</span></label>
          <input type="datetime-local" name="open_at" id="qm_open" class="w-full border border-slate-200 rounded-xl px-3 py-2 text-xs">
        </div>
        <div>
          <label class="block text-xs font-black text-slate-500 mb-1">ปิดสอบ <span class="font-normal text-slate-400">(เว้นว่าง=ไม่จำกัด)</span></label>
          <input type="datetime-local" name="close_at" id="qm_close" class="w-full border border-slate-200 rounded-xl px-3 py-2 text-xs">
        </div>
      </div>

      <div class="flex flex-wrap items-center justify-between gap-3 pt-1">
        <label class="flex items-center gap-2 text-xs font-bold text-slate-700 cursor-pointer">
          <input type="checkbox" name="show_answer" id="qm_show_ans" value="1" checked class="accent-teal-600">
          แสดงเฉลยหลังส่งคำตอบ
        </label>
        <select name="status" id="qm_status" class="border border-slate-200 rounded-xl px-3 py-1.5 text-xs font-bold">
          <option value="published">เปิดให้นักเรียนเห็น</option>
          <option value="draft">ซ่อนไว้ก่อน (ฉบับร่าง)</option>
        </select>
      </div>

      <div class="flex justify-end gap-3 pt-2 border-t border-slate-100">
        <button type="button" onclick="closeModal('quizModal')" class="px-4 py-2 border border-slate-200 text-slate-600 text-xs font-bold rounded-xl">ยกเลิก</button>
        <button type="submit" class="px-5 py-2 bg-teal-600 text-white text-xs font-bold rounded-xl shadow-lg shadow-teal-200 hover:bg-teal-700 transition-all">
          <i class="fas fa-save mr-1"></i>บันทึก
        </button>
      </div>
    </form>
  </div>
</div>

<script>
function openModal(id){const el=document.getElementById(id);el.classList.remove('hidden');el.classList.add('flex');}
function closeModal(id){const el=document.getElementById(id);el.classList.add('hidden');el.classList.remove('flex');}

function toDtLocal(v){
  if (!v) return '';
  return String(v).replace(' ', 'T').slice(0, 16);
}

function openAddQuizModal(presetTopicId){
  document.getElementById('quizModalTitle').innerHTML = '<i class="fas fa-tasks mr-2 text-teal-600"></i>สร้างแบบทดสอบย่อยใหม่';
  document.getElementById('qm_action').value = 'add';
  document.getElementById('qm_id').value = '0';
  document.getElementById('qm_title').value = '';
  document.getElementById('qm_desc').value = '';
  document.getElementById('qm_link').value = presetTopicId ? ('topic:' + presetTopicId) : '';
  document.getElementById('qm_order').value = '<?=$next_order?>';
  document.getElementById('qm_pass').value = '3';
  document.getElementById('qm_max_att').value = '3';
  document.getElementById('qm_random').value = '0';
  document.getElementById('qm_open').value = '';
  document.getElementById('qm_close').value = '';
  document.getElementById('qm_show_ans').checked = true;
  document.getElementById('qm_status').value = 'published';
  openModal('quizModal');
}

function openEditQuizModal(q){
  document.getElementById('quizModalTitle').innerHTML = '<i class="fas fa-cog mr-2 text-amber-500"></i>ตั้งค่าแบบทดสอบย่อย';
  document.getElementById('qm_action').value = 'edit';
  document.getElementById('qm_id').value = q.id;
  document.getElementById('qm_title').value = q.title || '';
  document.getElementById('qm_desc').value = q.description || '';
  if (q.topic_id) document.getElementById('qm_link').value = 'topic:' + q.topic_id;
  else if (q.unit_id) document.getElementById('qm_link').value = 'unit:' + q.unit_id;
  else document.getElementById('qm_link').value = '';
  document.getElementById('qm_order').value = q.order_no || 1;
  document.getElementById('qm_pass').value = q.pass_score ?? 1;
  document.getElementById('qm_max_att').value = q.max_attempts ?? 3;
  document.getElementById('qm_random').value = q.random_count ?? 0;
  document.getElementById('qm_open').value = toDtLocal(q.open_at);
  document.getElementById('qm_close').value = toDtLocal(q.close_at);
  document.getElementById('qm_show_ans').checked = Number(q.show_answer) === 1;
  document.getElementById('qm_status').value = q.status || 'published';
  openModal('quizModal');
}

<?php if ($preselect_topic_id > 0 && $tables_ready): ?>
document.addEventListener('DOMContentLoaded', () => openAddQuizModal(<?=$preselect_topic_id?>));
<?php endif; ?>
</script>

<?php require_once __DIR__ . '/../components/layout_end.php'; ?>
