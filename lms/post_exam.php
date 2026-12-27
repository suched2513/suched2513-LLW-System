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

$unit_id = (int)($_GET['unit_id'] ?? $_POST['unit_id'] ?? 0);
if (!$unit_id) { header('Location: subjects.php'); exit(); }
$unit = lms_get_owned_unit($pdo, $unit_id, $is_admin, $teacher_id);
if (!$unit) { header('Location: subjects.php'); exit(); }
$subject_id = (int)$unit['subject_id'];
$subject = $pdo->prepare("SELECT * FROM lms_subjects WHERE id=?"); $subject->execute([$subject_id]); $subject = $subject->fetch();

$question_types = lms_question_types();

if (isset($_GET['export']) || isset($_GET['template'])) {
    $fn = isset($_GET['export']) ? 'lms_post_exam_'.$unit_id.'_'.date('YmdHis').'.csv' : 'lms_post_exam_template.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="'.$fn.'"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF));
    fputcsv($out, ['คำถาม','ตัวเลือก1','ตัวเลือก2','ตัวเลือก3','ตัวเลือก4','เฉลย(1-5 หรือ ก-จ)','ตัวเลือก5(ไม่บังคับ)']);
    if (isset($_GET['export'])) {
        $st = $pdo->prepare("SELECT question_text,choice1,choice2,choice3,choice4,correct_answer,choice5 FROM lms_post_questions WHERE unit_id=? AND question_type='choice' ORDER BY id");
        $st->execute([$unit_id]);
        foreach ($st->fetchAll() as $r) fputcsv($out, $r);
    } else {
        fputcsv($out, ['ข้อใดคืออวัยวะในระบบย่อยอาหาร?','กระเพาะอาหาร','หัวใจ','ปอด','ไต','1','']);
        fputcsv($out, ['น้ำดีสร้างมาจากอวัยวะใด?','ตับอ่อน','ตับ','ถุงน้ำดี','ม้าม','ข','']);
    }
    fclose($out); exit();
}

function lms_parse_lines(string $raw): array {
    $lines = array_map('trim', explode("\n", str_replace("\r", '', $raw)));
    return array_values(array_filter($lines, fn($l) => $l !== ''));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'bulk_delete') {
        $ids = array_values(array_filter(array_map('intval', $_POST['ids'] ?? []), fn($v) => $v > 0));
        if (!empty($ids)) {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $pdo->prepare("DELETE FROM lms_post_questions WHERE unit_id=? AND id IN ($ph)");
            $stmt->execute(array_merge([$unit_id], $ids));
            $deleted = $stmt->rowCount();
            $msg = "success:ลบข้อสอบที่เลือกแล้ว $deleted ข้อ";
        } else {
            $msg = 'error:กรุณาเลือกข้อสอบที่ต้องการลบ';
        }
        header('Location: post_exam.php?unit_id='.$unit_id.'&msg='.urlencode($msg)); exit();
    }

    if ($action === 'copy_from_pre') {
        $src = $pdo->prepare("SELECT question_text,question_type,question_img,choice1,choice2,choice3,choice4,choice5,correct_answer,options_json,correct_json FROM lms_pre_questions WHERE unit_id=? ORDER BY id");
        $src->execute([$unit_id]);
        $rows = $src->fetchAll();
        if (empty($rows)) {
            header('Location: post_exam.php?unit_id='.$unit_id.'&msg='.urlencode('error:ยังไม่มีข้อสอบก่อนเรียนในหน่วยนี้ให้คัดลอก')); exit();
        }
        $ins = $pdo->prepare("INSERT INTO lms_post_questions (subject_id,unit_id,question_text,question_type,question_img,choice1,choice2,choice3,choice4,choice5,correct_answer,options_json,correct_json) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)");
        $pdo->beginTransaction();
        try {
            foreach ($rows as $r) {
                $ins->execute([
                    $subject_id, $unit_id, $r['question_text'], $r['question_type'] ?? 'choice', $r['question_img'] ?? null,
                    $r['choice1'] ?? '', $r['choice2'] ?? '', $r['choice3'] ?? '', $r['choice4'] ?? '', $r['choice5'] ?? '',
                    $r['correct_answer'], $r['options_json'] ?? null, $r['correct_json'] ?? null
                ]);
            }
            $pdo->commit();
            $cnt = count($rows);
            header('Location: post_exam.php?unit_id='.$unit_id.'&msg='.urlencode("success:คัดลอกข้อสอบจากก่อนเรียนมาสำเร็จ $cnt ข้อ")); exit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('[LMS copy_from_pre] ' . $e->getMessage());
            header('Location: post_exam.php?unit_id='.$unit_id.'&msg='.urlencode('error:เกิดข้อผิดพลาดในการคัดลอกข้อสอบ')); exit();
        }
    }

    if ($action === 'import' && !empty($_FILES['csv_file']['name'])) {
        $parsed = lms_parse_exam_csv($_FILES['csv_file']['tmp_name']);
        if (!$parsed['ok']) {
            header('Location: post_exam.php?unit_id='.$unit_id.'&msg='.urlencode('error:' . ($parsed['error'] ?: 'ไม่สามารถนำเข้าไฟล์ CSV ได้')));
            exit();
        }

        $cnt = 0;
        $stmt = $pdo->prepare("INSERT INTO lms_post_questions (subject_id,unit_id,question_text,choice1,choice2,choice3,choice4,choice5,correct_answer) VALUES (?,?,?,?,?,?,?,?,?)");
        $pdo->beginTransaction();
        try {
            foreach ($parsed['rows'] as $r) {
                $stmt->execute([
                    $subject_id,
                    $unit_id,
                    $r['question_text'],
                    $r['choice1'],
                    $r['choice2'],
                    $r['choice3'],
                    $r['choice4'],
                    $r['choice5'],
                    $r['correct_answer']
                ]);
                $cnt++;
            }
            $pdo->commit();
            header('Location: post_exam.php?unit_id='.$unit_id.'&msg='.urlencode("success:นำเข้าข้อสอบสำเร็จ $cnt ข้อ"));
            exit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('[LMS post import] ' . $e->getMessage());
            header('Location: post_exam.php?unit_id='.$unit_id.'&msg='.urlencode('error:เกิดข้อผิดพลาดในการบันทึกข้อมูล'));
            exit();
        }
    }

    $qtext = trim($_POST['question_text'] ?? '');
    $qtype = array_key_exists($_POST['question_type'] ?? '', $question_types) ? $_POST['question_type'] : 'choice';
    $id    = (int)($_POST['id'] ?? 0);

    $qimg = !empty($_POST['remove_qimg']) ? null : (trim($_POST['old_qimg'] ?? '') ?: null);

    $c = [1=>'',2=>'',3=>'',4=>'',5=>''];
    $ans = null; $options_json = null; $correct_json = null;

    try {
        if (!$qtext) throw new Exception('กรุณาระบุคำถาม');

        if (!empty($_FILES['question_img']['name'])) {
            $qimg = lms_save_question_image($_FILES['question_img'], 'poq_');
        }

        if (in_array($qtype, ['choice','multi_choice'], true)) {
            $c = [1=>trim($_POST['choice1']??''),2=>trim($_POST['choice2']??''),3=>trim($_POST['choice3']??''),4=>trim($_POST['choice4']??''),5=>trim($_POST['choice5']??'')];
            if (!$c[1] || !$c[2] || !$c[3] || !$c[4]) throw new Exception('กรุณากรอกตัวเลือกให้ครบ 4 ข้อ');
            if ($qtype === 'choice') {
                $ans = (int)($_POST['correct_answer'] ?? 1);
            } else {
                $sel = array_map('intval', $_POST['correct_multi'] ?? []);
                if (empty($sel)) throw new Exception('กรุณาเลือกเฉลยอย่างน้อย 1 ข้อ');
                $correct_json = json_encode(array_values($sel));
            }
        } elseif ($qtype === 'true_false') {
            $ans = (int)($_POST['tf_answer'] ?? 1);
        } elseif ($qtype === 'fill_blank') {
            $accepted = lms_parse_lines($_POST['fill_answers'] ?? '');
            if (empty($accepted)) throw new Exception('กรุณาระบุคำตอบที่ยอมรับอย่างน้อย 1 คำตอบ');
            $correct_json = json_encode($accepted, JSON_UNESCAPED_UNICODE);
        } elseif ($qtype === 'matching') {
            $left  = lms_parse_lines($_POST['matching_left'] ?? '');
            $right = lms_parse_lines($_POST['matching_right'] ?? '');
            if (empty($left) || count($left) !== count($right)) throw new Exception('รายการซ้ายและขวาต้องมีจำนวนเท่ากันและไม่ว่าง');
            $options_json = json_encode(['left'=>$left,'right'=>$right], JSON_UNESCAPED_UNICODE);
        } elseif ($qtype === 'ordering') {
            $items = lms_parse_lines($_POST['ordering_items'] ?? '');
            if (count($items) < 2) throw new Exception('กรุณาระบุรายการอย่างน้อย 2 รายการ (เรียงตามลำดับที่ถูกต้อง)');
            $options_json = json_encode($items, JSON_UNESCAPED_UNICODE);
        }
        // text / upload: no extra fields needed

        if ($action === 'add') {
            $pdo->prepare("INSERT INTO lms_post_questions (subject_id,unit_id,question_text,question_type,question_img,choice1,choice2,choice3,choice4,choice5,correct_answer,options_json,correct_json) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)")
                ->execute([$subject_id,$unit_id,$qtext,$qtype,$qimg,$c[1],$c[2],$c[3],$c[4],$c[5],$ans,$options_json,$correct_json]);
            $msg = 'success:เพิ่มข้อสอบสำเร็จ';
        } elseif ($action === 'edit') {
            $pdo->prepare("UPDATE lms_post_questions SET question_text=?,question_type=?,question_img=?,choice1=?,choice2=?,choice3=?,choice4=?,choice5=?,correct_answer=?,options_json=?,correct_json=? WHERE id=? AND unit_id=?")
                ->execute([$qtext,$qtype,$qimg,$c[1],$c[2],$c[3],$c[4],$c[5],$ans,$options_json,$correct_json,$id,$unit_id]);
            $msg = 'success:แก้ไขสำเร็จ';
        }
    } catch (Exception $e) { $msg = 'error:'.$e->getMessage(); }
    header('Location: post_exam.php?unit_id='.$unit_id.'&msg='.urlencode($msg)); exit();
}
if (isset($_GET['action']) && $_GET['action'] === 'delete') {
    $pdo->prepare("DELETE FROM lms_post_questions WHERE id=? AND unit_id=?")->execute([(int)$_GET['id'],$unit_id]);
    header('Location: post_exam.php?unit_id='.$unit_id.'&msg='.urlencode('success:ลบสำเร็จ')); exit();
}
if (isset($_GET['msg'])) $msg = $_GET['msg'];

$st = $pdo->prepare("SELECT * FROM lms_post_questions WHERE unit_id=? ORDER BY id");
$st->execute([$unit_id]);
$questions = $st->fetchAll();
$total = count($questions);

$stPreCnt = $pdo->prepare("SELECT COUNT(*) FROM lms_pre_questions WHERE unit_id=?");
$stPreCnt->execute([$unit_id]);
$pre_total = (int)$stPreCnt->fetchColumn();

$pageTitle    = 'ข้อสอบหลังเรียน';
$pageSubtitle = htmlspecialchars($unit['unit_name'],ENT_QUOTES,'UTF-8');
$activeSystem = 'lms';
require_once __DIR__ . '/../components/layout_start.php';
?>

<?php if ($msg): ?>
<script>document.addEventListener('DOMContentLoaded',()=>{
  const p='<?=addslashes($msg)?>'.split(':');
  Swal.fire({icon:p[0]==='success'?'success':'error',title:p[0]==='success'?'สำเร็จ':'ผิดพลาด',text:p[1],confirmButtonColor:'#7C3AED',timer:p[0]==='success'?2000:undefined,showConfirmButton:p[0]!=='success'});
});</script>
<?php endif; ?>

<div class="flex flex-wrap items-center justify-between gap-4 mb-4">
  <div class="flex items-center gap-3">
    <div class="w-10 h-10 rounded-xl flex items-center justify-center shadow-lg bg-gradient-to-br from-rose-500 to-red-600">
      <i class="fas fa-clipboard-check text-white"></i>
    </div>
    <div>
      <a href="<?=$base_path?>/lms/units.php?subject_id=<?=$subject_id?>" class="inline-flex items-center gap-2 px-4 py-2.5 min-h-[44px] rounded-2xl bg-white border border-slate-200 text-slate-600 text-sm font-bold shadow-sm hover:bg-slate-50 hover:text-slate-800 hover:shadow-md transition-all mb-3"><i class="fas fa-arrow-left mr-1"></i>หน่วยการเรียนรู้</a>
      <h2 class="text-lg font-black text-slate-800">ข้อสอบหลังเรียน</h2>
      <p class="text-xs text-slate-400"><?=$total?> ข้อ · หน่วย: <?=htmlspecialchars($unit['unit_name'],ENT_QUOTES,'UTF-8')?> · <?=htmlspecialchars($subject['subject_name'] ?? '',ENT_QUOTES,'UTF-8')?></p>
    </div>
  </div>
  <div class="flex gap-2 flex-wrap">
    <?php if ($total > 0): ?>
    <button type="button" onclick="openPreviewModal(_allQuestions, 'ตัวอย่างข้อสอบหลังเรียน (<?=$total?> ข้อ)', '<?=$base_path?>/uploads/lms/questions/')" class="px-3 py-2 bg-violet-100 text-violet-700 text-xs font-bold rounded-xl hover:bg-violet-200 transition-all">
      <i class="fas fa-eye mr-1"></i> ดูตัวอย่าง
    </button>
    <?php endif; ?>
    <?php if ($pre_total > 0): ?>
    <form id="copyFromPreForm" method="POST" class="inline">
      <input type="hidden" name="action" value="copy_from_pre">
      <input type="hidden" name="unit_id" value="<?=$unit_id?>">
      <button type="button" onclick="confirmCopyExam('copyFromPreForm', 'คัดลอกข้อสอบจากก่อนเรียน?', 'ระบบจะคัดลอกข้อสอบก่อนเรียนทั้งหมด <?=$pre_total?> ข้อ มาเพิ่มในข้อสอบหลังเรียนของหน่วยนี้')" class="px-3 py-2 bg-blue-100 text-blue-700 text-xs font-bold rounded-xl hover:bg-blue-200 transition-all">
        <i class="fas fa-copy mr-1"></i> คัดลอกจากก่อนเรียน (<?=$pre_total?>)
      </button>
    </form>
    <?php endif; ?>
    <a href="post_exam.php?unit_id=<?=$unit_id?>&template=1" class="px-3 py-2 bg-slate-100 text-slate-600 text-xs font-bold rounded-xl hover:bg-slate-200 transition-all">
      <i class="fas fa-download mr-1"></i> Template CSV
    </a>
    <button onclick="openModal('importModal')" class="px-3 py-2 bg-emerald-500 text-white text-xs font-bold rounded-xl hover:bg-emerald-600 transition-all shadow-lg shadow-emerald-200">
      <i class="fas fa-file-import mr-1"></i> Import CSV
    </button>
    <a href="post_exam.php?unit_id=<?=$unit_id?>&export=1" class="px-3 py-2 bg-slate-500 text-white text-xs font-bold rounded-xl hover:bg-slate-600 transition-all">
      <i class="fas fa-file-export mr-1"></i> Export
    </a>
    <button onclick="openAddModal()" class="px-3 py-2 bg-rose-600 text-white text-xs font-bold rounded-xl shadow-lg shadow-rose-200 hover:bg-rose-700 transition-all">
      <i class="fas fa-plus mr-1"></i> เพิ่มข้อสอบ
    </button>
  </div>
</div>

<?=lms_render_unit_exam_tabs($unit_id, 'post', $pre_total, $total, $base_path)?>

<p class="text-xs text-slate-400 mb-4"><i class="fas fa-info-circle mr-1"></i>Import/Export CSV รองรับเฉพาะข้อสอบประเภท "ปรนัยหนึ่งคำตอบ" — ประเภทอื่นให้เพิ่มผ่านฟอร์มโดยตรง</p>

<form id="bulkDeleteForm" method="POST">
<input type="hidden" name="action" value="bulk_delete">
<input type="hidden" name="unit_id" value="<?=$unit_id?>">

<div id="bulkBar" class="hidden items-center justify-between gap-3 mb-3 px-4 py-2.5 bg-rose-50 border border-rose-200 rounded-2xl">
  <span class="text-xs font-bold text-rose-700"><i class="fas fa-check-square mr-1.5"></i>เลือกอยู่ <span id="bulkCount">0</span> ข้อ</span>
  <button type="button" onclick="submitBulkDelete()" class="px-3 py-1.5 bg-rose-600 text-white text-xs font-bold rounded-xl hover:bg-rose-700 transition-all">
    <i class="fas fa-trash mr-1"></i> ลบที่เลือกทั้งหมด
  </button>
</div>

<div class="bg-white rounded-2xl shadow-xl shadow-slate-100/50 border border-slate-100 overflow-hidden">
  <table class="w-full text-sm">
    <thead class="bg-slate-50 text-xs text-slate-400 font-black uppercase tracking-wider">
      <tr>
        <th class="px-4 py-3 w-10 text-center">
          <input type="checkbox" id="chkAll" onchange="toggleSelectAll(this)" class="accent-rose-600 rounded" title="เลือกทั้งหมด">
        </th>
        <th class="px-3 py-3 w-12 text-center">#</th>
        <th class="px-5 py-3 text-left">คำถาม</th>
        <th class="px-5 py-3 text-center w-32">ประเภท</th>
        <th class="px-5 py-3 text-center w-28">จัดการ</th>
      </tr>
    </thead>
    <tbody class="divide-y divide-slate-50">
      <?php if (empty($questions)): ?>
      <tr><td colspan="5" class="py-16 text-center text-slate-300"><i class="fas fa-clipboard-check text-4xl mb-3 block opacity-30"></i>ยังไม่มีข้อสอบ</td></tr>
      <?php endif; ?>
      <?php foreach ($questions as $i => $q):
        $qtype = $q['question_type'] ?? 'choice';
        $meta  = $question_types[$qtype] ?? ['label'=>$qtype,'icon'=>'bi-question'];
      ?>
      <tr class="hover:bg-slate-50/50 transition-colors">
        <td class="px-4 py-3 text-center">
          <input type="checkbox" name="ids[]" value="<?=(int)$q['id']?>" onchange="updateBulkBar()" class="q-chk accent-rose-600 rounded">
        </td>
        <td class="px-3 py-3 text-center text-slate-400"><?=$i+1?></td>
        <td class="px-5 py-3">
          <div class="font-medium text-slate-700 text-xs flex items-center gap-1.5 flex-wrap">
            <span><?=htmlspecialchars(mb_substr($q['question_text'],0,100),ENT_QUOTES,'UTF-8')?></span>
            <?php if (!empty($q['question_img'])): ?>
            <span class="px-1.5 py-0.5 bg-violet-50 text-violet-600 rounded text-[10px] font-bold"><i class="fas fa-image mr-0.5"></i>มีรูป</span>
            <?php endif; ?>
          </div>
          <?php if ($qtype === 'choice'): ?>
          <div class="flex flex-wrap gap-1 mt-1">
            <?php for ($n=1;$n<=5;$n++): if ($n===5 && empty($q['choice5'])) continue; ?>
            <span class="px-2 py-0.5 <?=$q['correct_answer']==$n?'bg-emerald-100 text-emerald-700 font-black':'bg-slate-100 text-slate-400'?> text-xs rounded-full">
              <?=$n?>. <?=htmlspecialchars(mb_substr($q["choice{$n}"],0,20),ENT_QUOTES,'UTF-8')?>
            </span>
            <?php endfor; ?>
          </div>
          <?php elseif ($qtype === 'true_false'): ?>
          <div class="mt-1 text-xs text-emerald-600 font-bold">เฉลย: <?=$q['correct_answer']==1?'ถูก':'ผิด'?></div>
          <?php endif; ?>
        </td>
        <td class="px-5 py-3 text-center">
          <span class="px-2.5 py-1 bg-rose-50 text-rose-600 text-xs font-black rounded-full"><i class="<?=htmlspecialchars($meta['icon'],ENT_QUOTES,'UTF-8')?> mr-1"></i><?=htmlspecialchars($meta['label'],ENT_QUOTES,'UTF-8')?></span>
        </td>
        <td class="px-5 py-3">
          <div class="flex gap-2 justify-center">
            <button type="button" onclick="openEdit(<?=htmlspecialchars(json_encode($q),ENT_QUOTES,'UTF-8')?>)"
              class="px-2.5 py-1.5 bg-amber-400 text-white text-xs font-bold rounded-lg hover:bg-amber-500 transition-all"><i class="fas fa-edit"></i></button>
            <button type="button" onclick="confirmDel('post_exam.php?action=delete&id=<?=$q['id']?>&unit_id=<?=$unit_id?>')"
              class="px-2.5 py-1.5 bg-rose-500 text-white text-xs font-bold rounded-lg hover:bg-rose-600 transition-all"><i class="fas fa-trash"></i></button>
          </div>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>
</form>

<?php foreach ([['add','เพิ่มข้อสอบหลังเรียน'],['edit','แก้ไขข้อสอบ']] as [$mid,$mtitle]): ?>
<div id="<?=$mid?>Modal" class="fixed inset-0 z-50 hidden items-center justify-center p-4" style="background:rgba(0,0,0,0.4)">
  <div class="bg-white rounded-2xl shadow-2xl w-full max-w-xl max-h-[90vh] overflow-y-auto">
    <div class="flex items-center justify-between px-6 py-4 border-b border-slate-100 sticky top-0 bg-white z-10">
      <h3 class="font-black text-slate-800"><i class="fas fa-clipboard-check mr-2 text-rose-500"></i><?=$mtitle?></h3>
      <button type="button" onclick="closeModal('<?=$mid?>Modal')" class="text-slate-400 hover:text-slate-600"><i class="fas fa-times text-lg"></i></button>
    </div>
    <form method="POST" enctype="multipart/form-data" class="p-6 space-y-4">
      <input type="hidden" name="action" value="<?=$mid?>">
      <input type="hidden" name="unit_id" value="<?=$unit_id?>">
      <?php if ($mid==='edit'): ?>
      <input type="hidden" name="id" id="peq_id">
      <input type="hidden" name="old_qimg" id="peq_qimg">
      <?php endif; ?>
      <div>
        <label class="block text-xs font-black text-slate-500 mb-2">ประเภทคำถาม</label>
        <select name="question_type" id="<?=$mid?>_qtype" onchange="renderQFields('<?=$mid?>')" class="w-full border border-slate-200 rounded-xl px-3 py-2 text-sm focus:ring-2 focus:ring-rose-400 outline-none" <?=$mid==='edit'?'disabled':''?>>
          <?php foreach ($question_types as $key => $meta): ?>
          <option value="<?=$key?>"><?=htmlspecialchars($meta['label'],ENT_QUOTES,'UTF-8')?></option>
          <?php endforeach; ?>
        </select>
        <?php if ($mid === 'edit'): ?>
        <input type="hidden" name="question_type" id="<?=$mid?>_qtype_hidden">
        <p class="text-[10px] text-slate-400 mt-1">เปลี่ยนประเภทคำถามหลังสร้างแล้วไม่ได้ — ลบแล้วสร้างใหม่หากต้องการเปลี่ยน</p>
        <?php endif; ?>
      </div>
      <div>
        <label class="block text-xs font-black text-slate-500 mb-1">คำถาม <span class="text-rose-500">*</span></label>
        <textarea name="question_text" id="<?=$mid?>_pqtext" rows="3" required class="w-full border border-slate-200 rounded-xl px-3 py-2 text-sm focus:ring-2 focus:ring-rose-400 outline-none resize-none" placeholder="พิมพ์คำถาม..."></textarea>
      </div>
      <div>
        <label class="block text-xs font-black text-slate-500 mb-1">รูปภาพประกอบคำถาม <span class="font-normal text-slate-400">(ไม่บังคับ — JPG, PNG, WEBP ไม่เกิน 5MB)</span></label>
        <?php if ($mid === 'edit'): ?>
        <div id="peq_img_preview" class="hidden mb-2 p-2 bg-slate-50 border border-slate-200 rounded-xl flex items-center gap-3">
          <img id="peq_img_tag" src="" alt="" class="h-14 rounded-lg border border-slate-200">
          <label class="flex items-center gap-1.5 text-xs text-rose-600 font-bold cursor-pointer">
            <input type="checkbox" name="remove_qimg" id="peq_remove_img" value="1" class="accent-rose-600"> ลบรูปภาพนี้
          </label>
        </div>
        <?php endif; ?>
        <input type="file" name="question_img" accept="image/jpeg,image/png,image/gif,image/webp" class="w-full border border-slate-200 rounded-xl px-3 py-1.5 text-xs">
      </div>
      <div id="<?=$mid?>_fields"></div>
      <div class="flex justify-end gap-3 pt-2">
        <button type="button" onclick="closeModal('<?=$mid?>Modal')" class="px-4 py-2 border border-slate-200 text-slate-600 text-xs font-bold rounded-xl hover:bg-slate-50 transition-all">ยกเลิก</button>
        <button type="submit" class="px-4 py-2 bg-rose-600 text-white text-xs font-bold rounded-xl shadow-lg shadow-rose-200 hover:bg-rose-700 transition-all"><i class="fas fa-save mr-1"></i>บันทึก</button>
      </div>
    </form>
  </div>
</div>
<?php endforeach; ?>

<div id="importModal" class="fixed inset-0 z-50 hidden items-center justify-center p-4" style="background:rgba(0,0,0,0.4)">
  <div class="bg-white rounded-2xl shadow-2xl w-full max-w-sm">
    <div class="flex items-center justify-between px-6 py-4 border-b border-slate-100">
      <h3 class="font-black text-slate-800"><i class="fas fa-file-import mr-2 text-emerald-500"></i>Import CSV</h3>
      <button type="button" onclick="closeModal('importModal')" class="text-slate-400 hover:text-slate-600"><i class="fas fa-times text-lg"></i></button>
    </div>
    <form method="POST" enctype="multipart/form-data" class="p-6">
      <input type="hidden" name="action" value="import">
      <input type="hidden" name="unit_id" value="<?=$unit_id?>">
      <div class="mb-4 bg-emerald-50 border border-emerald-100 rounded-xl p-3 text-[11px] text-emerald-800 space-y-1">
        <p class="font-bold flex items-center gap-1"><i class="fas fa-check-circle text-emerald-600"></i> รองรับไฟล์ CSV ทุกรูปแบบ:</p>
        <ul class="list-disc list-inside text-slate-600 space-y-0.5 pl-1">
          <li>เซฟจาก Excel ภาษาไทย (UTF-8, Windows-874, TIS-620)</li>
          <li>ช่องเฉลย ใส่ได้ทั้ง <strong>1-5</strong> หรือ <strong>ก, ข, ค, ง, จ</strong> หรือ <strong>A, B, C, D</strong></li>
          <li>รองรับทั้งเครื่องหมายจุลภาค (,) และอัฒภาค (;)</li>
        </ul>
      </div>
      <input type="file" name="csv_file" accept=".csv" required class="w-full border border-slate-200 rounded-xl px-3 py-2 text-sm mb-4">
      <div class="flex justify-end gap-3">
        <button type="button" onclick="closeModal('importModal')" class="px-4 py-2 border border-slate-200 text-slate-600 text-xs font-bold rounded-xl">ยกเลิก</button>
        <button type="submit" class="px-4 py-2 bg-emerald-500 text-white text-xs font-bold rounded-xl shadow-lg shadow-emerald-200 hover:bg-emerald-600 transition-all"><i class="fas fa-upload mr-1"></i>นำเข้า</button>
      </div>
    </form>
  </div>
</div>

<?=lms_render_exam_preview_modal()?>

<script>
const _allQuestions = <?=json_encode($questions, JSON_UNESCAPED_UNICODE)?>;
<?=lms_exam_admin_js_helpers()?>

function openAddModal() {
  document.getElementById('add_qtype').value = 'choice';
  document.getElementById('add_pqtext').value = '';
  renderQFields('add');
  openModal('addModal');
}

function openEdit(q){
  document.getElementById('peq_id').value=q.id;
  document.getElementById('peq_qimg').value=q.question_img||'';
  document.getElementById('edit_pqtext').value=q.question_text;
  const qtype = q.question_type || 'choice';
  document.getElementById('edit_qtype').value = qtype;
  document.getElementById('edit_qtype_hidden').value = qtype;
  const imgBox = document.getElementById('peq_img_preview');
  const imgTag = document.getElementById('peq_img_tag');
  const rmChk  = document.getElementById('peq_remove_img');
  if (rmChk) rmChk.checked = false;
  if (q.question_img && imgBox && imgTag) {
    imgTag.src = '<?=$base_path?>/uploads/lms/questions/' + q.question_img;
    imgBox.classList.remove('hidden');
  } else if (imgBox) {
    imgBox.classList.add('hidden');
  }
  renderQFields('edit', q);
  openModal('editModal');
}
</script>

<?php require_once __DIR__ . '/../components/layout_end.php'; ?>
