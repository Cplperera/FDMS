<?php
require_once "../../includes/auth.php";
require_once "../../config/database.php";

/* Persistent per-incident image counter: deleted image numbers are never reused. */
$conn->query("CREATE TABLE IF NOT EXISTS incident_image_sequences (
    incident_id INT(11) NOT NULL,
    last_number INT(11) NOT NULL DEFAULT 0,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (incident_id),
    CONSTRAINT fk_incident_image_sequence_incident FOREIGN KEY (incident_id)
        REFERENCES event_incidents(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

function e($value) { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }

$event_id = filter_input(INPUT_GET,'event_id',FILTER_VALIDATE_INT);
if (!$event_id || $event_id<=0) die("Invalid Event ID.");
$stmt=$conn->prepare("SELECT id,event_no,event_title,delegation_name,country,start_date,end_date FROM events WHERE id=? AND is_deleted=0 LIMIT 1");
$stmt->bind_param("i",$event_id); $stmt->execute(); $event=$stmt->get_result()->fetch_assoc(); $stmt->close();
if (!$event) die("Event not found.");
$groups=$conn->query("SELECT id,group_name FROM incident_groups WHERE status='Active' ORDER BY group_name");
$errors=[];
$incident_date=$_POST['incident_date']??''; $incident_time=$_POST['incident_time']??'';
$incident_title=trim($_POST['incident_title']??''); $group_id=(int)($_POST['group_id']??0);
$type_id=(int)($_POST['type_id']??0); $subtype_id=(int)($_POST['subtype_id']??0);
$location_country=trim($_POST['location_country']??''); $location_district=trim($_POST['location_district']??'');
$location_city=trim($_POST['location_city']??''); $location_name=trim($_POST['location_name']??'');
$location_address=trim($_POST['location_address']??''); $description=trim($_POST['description']??''); $remarks=trim($_POST['remarks']??'');
$validated_images=[]; $allowed_image_mimes=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
$max_image_size=5*1024*1024; $max_image_count=10;

if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'],$_POST['csrf_token'])) $errors[]="Invalid request. Please refresh the page.";
    if ($incident_date==='') $errors[]="Incident date is required.";
    else {
        $date=DateTime::createFromFormat('!Y-m-d',$incident_date);
        if (!$date || $date->format('Y-m-d')!==$incident_date) $errors[]="Invalid incident date.";
        elseif ($incident_date<$event['start_date'] || $incident_date>$event['end_date']) $errors[]="Incident date must be within the event period.";
    }
    if ($incident_time!=='') { $time=DateTime::createFromFormat('!H:i',$incident_time); if (!$time || $time->format('H:i')!==$incident_time) $errors[]="Invalid incident time."; }
    if ($incident_title==='') $errors[]="Incident title is required.";
    if (!$group_id || !$type_id || !$subtype_id) $errors[]="Please select Group, Type and Sub Type.";
    if ($location_name==='') $errors[]="Location name is required.";

    if (isset($_FILES['incident_images']) && is_array($_FILES['incident_images']['name'])) {
        $image_count=count($_FILES['incident_images']['name']);
        if ($image_count>$max_image_count) $errors[]="You can upload a maximum of 10 images at a time.";
        if ($image_count<=$max_image_count) {
            $finfo=new finfo(FILEINFO_MIME_TYPE);
            for($i=0;$i<$image_count;$i++) {
                $upload_error=$_FILES['incident_images']['error'][$i]??UPLOAD_ERR_NO_FILE;
                if($upload_error===UPLOAD_ERR_NO_FILE) continue;
                if($upload_error!==UPLOAD_ERR_OK) { $errors[]="One of the images could not be uploaded. Please try again."; continue; }
                $tmp_name=$_FILES['incident_images']['tmp_name'][$i]??''; $file_size=(int)($_FILES['incident_images']['size'][$i]??0);
                $original_name=basename((string)($_FILES['incident_images']['name'][$i]??''));
                if(!is_uploaded_file($tmp_name)) { $errors[]="An invalid image upload was detected."; continue; }
                if($file_size<=0 || $file_size>$max_image_size) { $errors[]="Each image must be smaller than or equal to 5 MB."; continue; }
                $mime_type=$finfo->file($tmp_name);
                if(!isset($allowed_image_mimes[$mime_type])) { $errors[]="Only JPG, JPEG, PNG and WEBP images are allowed."; continue; }
                $validated_images[]=['tmp_name'=>$tmp_name,'original_name'=>function_exists('mb_substr')?mb_substr($original_name,0,255,'UTF-8'):substr($original_name,0,255),'mime_type'=>$mime_type,'file_size'=>$file_size,'extension'=>$allowed_image_mimes[$mime_type]];
            }
        }
    }

    if($group_id && $type_id && $subtype_id) {
        $check=$conn->prepare("SELECT s.id FROM incident_groups g INNER JOIN incident_types t ON t.group_id=g.id INNER JOIN incident_subtypes s ON s.type_id=t.id WHERE g.id=? AND t.id=? AND s.id=? AND g.status='Active' AND t.status='Active' AND s.status='Active' LIMIT 1");
        $check->bind_param("iii",$group_id,$type_id,$subtype_id); $check->execute();
        $valid_classification=$check->get_result()->num_rows>0; $check->close();
        if(!$valid_classification) $errors[]="Invalid incident classification selected.";
    }

    if(empty($errors)) {
        $moved_image_paths=[];
        try {
            $project_root=dirname(__DIR__,2); $upload_directory=$project_root.DIRECTORY_SEPARATOR.'uploads'.DIRECTORY_SEPARATOR.'incidents';
            if(!is_dir($upload_directory) && !mkdir($upload_directory,0755,true) && !is_dir($upload_directory)) throw new Exception("Incident image upload folder could not be created.");
            $conn->begin_transaction();
            $lock=$conn->prepare("SELECT event_no,start_date,end_date FROM events WHERE id=? AND is_deleted=0 FOR UPDATE");
            $lock->bind_param("i",$event_id); $lock->execute(); $locked_event=$lock->get_result()->fetch_assoc(); $lock->close();
            if(!$locked_event) throw new Exception("Event is no longer available.");
            if($incident_date<$locked_event['start_date'] || $incident_date>$locked_event['end_date']) throw new Exception("Incident date is outside the event period.");

            $sequence=$conn->prepare("INSERT IGNORE INTO incident_sequences(event_id,last_number) VALUES(?,0)");
            $sequence->bind_param("i",$event_id); $sequence->execute(); $sequence->close();
            $seq=$conn->prepare("SELECT last_number FROM incident_sequences WHERE event_id=? FOR UPDATE");
            $seq->bind_param("i",$event_id); $seq->execute(); $seq_result=$seq->get_result()->fetch_assoc(); $seq->close();
            if(!$seq_result) throw new Exception("Incident sequence could not be loaded.");
            $next_number=(int)$seq_result['last_number']+1;
            $incident_no=$locked_event['event_no'].'/INC/'.str_pad($next_number,3,'0',STR_PAD_LEFT);

            $insert=$conn->prepare("INSERT INTO event_incidents(event_id,incident_no,incident_date,incident_time,incident_title,group_id,type_id,subtype_id,location_country,location_district,location_city,location_name,location_address,description,remarks,status,created_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'Recorded',?)");
            $created_by=(int)$_SESSION['user_id']; $incident_time_db=($incident_time!=='')?$incident_time:null;
            $insert->bind_param("issssiiisssssssi",$event_id,$incident_no,$incident_date,$incident_time_db,$incident_title,$group_id,$type_id,$subtype_id,$location_country,$location_district,$location_city,$location_name,$location_address,$description,$remarks,$created_by);
            if(!$insert->execute()) throw new Exception("Incident record could not be saved: ".$insert->error);
            $incident_id=(int)$conn->insert_id; $insert->close();

            /* Sequence is maintained separately so deleted image numbers are never reused. */
            $image_seq=$conn->prepare("INSERT INTO incident_image_sequences(incident_id,last_number) VALUES(?,0)");
            $image_seq->bind_param("i",$incident_id); $image_seq->execute(); $image_seq->close();
            if(!empty($validated_images)) {
                $image_insert=$conn->prepare("INSERT INTO incident_attachments(incident_id,image_number,original_filename,stored_filename,file_path,mime_type,file_size,uploaded_by) VALUES(?,?,?,?,?,?,?,?)");
                if(!$image_insert) throw new Exception("Incident image database statement could not be prepared.");
                $image_number=0;
                foreach($validated_images as $image) {
                    $image_number++;
                    $image_reference=$incident_no.'-'.$image_number;
                    /* Keep the exact reference in DB; use a filesystem-safe name on disk. */
                    $stored_filename=$image_reference.'.'.$image['extension'];
                    $physical_filename=preg_replace('/[^A-Za-z0-9._-]/','_',str_replace('/','_',$stored_filename));
                    $absolute_path=$upload_directory.DIRECTORY_SEPARATOR.$physical_filename; $relative_path='uploads/incidents/'.$physical_filename;
                    if(!move_uploaded_file($image['tmp_name'],$absolute_path)) throw new Exception("An incident image could not be saved.");
                    $moved_image_paths[]=$absolute_path;
                    $original_filename=$image['original_name']; $mime_type=$image['mime_type']; $file_size=(int)$image['file_size']; $uploaded_by=(int)$_SESSION['user_id'];
                    $image_insert->bind_param("iissssii",$incident_id,$image_number,$original_filename,$stored_filename,$relative_path,$mime_type,$file_size,$uploaded_by);
                    if(!$image_insert->execute()) throw new Exception("Incident image information could not be saved: ".$image_insert->error);
                }
                $image_insert->close();
                $seq_update=$conn->prepare("UPDATE incident_image_sequences SET last_number=? WHERE incident_id=?");
                $seq_update->bind_param("ii",$image_number,$incident_id); $seq_update->execute(); $seq_update->close();
            }
            $update=$conn->prepare("UPDATE incident_sequences SET last_number=? WHERE event_id=?");
            $update->bind_param("ii",$next_number,$event_id); $update->execute(); $update->close();
            $conn->commit();
            header("Location: ../events/view.php?id=".$event_id."&incident_created=1"); exit();
        } catch(Throwable $ex) {
            $conn->rollback();
            foreach($moved_image_paths as $moved_path) if(is_file($moved_path)) @unlink($moved_path);
            error_log("FDMS Incident Registration Error: ".$ex->getMessage());
            $errors[]="Incident registration failed. Please check the system error log or contact the administrator.";
        }
    }
}
?>
<!DOCTYPE html><html lang="en"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Register Incident | FDMS</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">
<style>body{background:#f4f7fe;font-family:Arial,sans-serif}.main-container{max-width:1100px;margin:35px auto}.page-header{background:#4318ff;color:#fff;padding:25px;border-radius:12px;margin-bottom:25px}.form-card{background:#fff;padding:25px;border-radius:12px;box-shadow:0 3px 15px rgba(0,0,0,.05);margin-bottom:22px}.section-title{font-size:17px;font-weight:700;color:#344767;border-bottom:1px solid #eee;padding-bottom:12px;margin-bottom:20px}.form-label{font-weight:600;color:#344767}.required{color:red}.btn-primary{background:#4318ff;border-color:#4318ff}.btn-primary:hover{background:#3210d8}</style>
</head><body><div class="container main-container">
<div class="page-header"><h3><i class="fa-solid fa-location-dot me-2"></i>Register New Incident</h3><p class="mb-0">Foreign Delegation Management System</p></div>
<?php if(!empty($errors)): ?><div class="alert alert-danger"><strong>Please correct the following:</strong><ul class="mb-0 mt-2"><?php foreach($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<div class="form-card"><h5 class="section-title"><i class="fa-solid fa-calendar-check me-2"></i>Event Information</h5><div class="row">
<div class="col-md-4 mb-3"><label class="form-label">Event Number</label><input type="text" class="form-control" value="<?= e($event['event_no']) ?>" readonly></div>
<div class="col-md-8 mb-3"><label class="form-label">Event Title</label><input type="text" class="form-control" value="<?= e($event['event_title']) ?>" readonly></div>
<div class="col-md-6 mb-3"><label class="form-label">Delegation</label><input type="text" class="form-control" value="<?= e($event['delegation_name']) ?>" readonly></div>
<div class="col-md-6 mb-3"><label class="form-label">Event Period</label><input type="text" class="form-control" value="<?= e($event['start_date']) ?> to <?= e($event['end_date']) ?>" readonly></div>
</div></div>
<form method="POST" enctype="multipart/form-data"><input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
<div class="form-card"><h5 class="section-title"><i class="fa-solid fa-file-lines me-2"></i>Incident Details</h5><div class="row">
<div class="col-md-6 mb-3"><label class="form-label">Incident Date <span class="required">*</span></label><input type="date" name="incident_date" class="form-control" required min="<?= e($event['start_date']) ?>" max="<?= e($event['end_date']) ?>" value="<?= e($incident_date) ?>"></div>
<div class="col-md-6 mb-3"><label class="form-label">Incident Time</label><input type="time" name="incident_time" class="form-control" value="<?= e($incident_time) ?>"></div>
<div class="col-12 mb-3"><label class="form-label">Incident Title <span class="required">*</span></label><input type="text" name="incident_title" class="form-control" required maxlength="255" placeholder="Enter incident title" value="<?= e($incident_title) ?>"></div>
</div></div>
<div class="form-card"><h5 class="section-title"><i class="fa-solid fa-sitemap me-2"></i>Incident Classification</h5><div class="row">
<div class="col-md-4 mb-3"><label class="form-label">Group <span class="required">*</span></label><select name="group_id" id="group_id" class="form-select" required><option value="">Select Group</option><?php while($group=$groups->fetch_assoc()): ?><option value="<?= (int)$group['id'] ?>" <?= $group_id===(int)$group['id']?'selected':'' ?>><?= e($group['group_name']) ?></option><?php endwhile; ?></select></div>
<div class="col-md-4 mb-3"><label class="form-label">Type <span class="required">*</span></label><select name="type_id" id="type_id" class="form-select" required><option value="">Select Type</option></select></div>
<div class="col-md-4 mb-3"><label class="form-label">Sub Type <span class="required">*</span></label><select name="subtype_id" id="subtype_id" class="form-select" required><option value="">Select Sub Type</option></select></div>
</div></div>
<div class="form-card"><h5 class="section-title"><i class="fa-solid fa-map-location-dot me-2"></i>Incident Location</h5><div class="row">
<div class="col-md-6 mb-3"><label class="form-label">Country</label><input type="text" name="location_country" class="form-control" value="<?= e($location_country?:'Sri Lanka') ?>"></div>
<div class="col-md-6 mb-3"><label class="form-label">District</label><input type="text" name="location_district" class="form-control" placeholder="Enter district" value="<?= e($location_district) ?>"></div>
<div class="col-md-6 mb-3"><label class="form-label">City / Town</label><input type="text" name="location_city" class="form-control" placeholder="Enter city or town" value="<?= e($location_city) ?>"></div>
<div class="col-md-6 mb-3"><label class="form-label">Location Name <span class="required">*</span></label><input type="text" name="location_name" class="form-control" required placeholder="e.g. Jaffna Public Library" value="<?= e($location_name) ?>"></div>
<div class="col-12 mb-3"><label class="form-label">Full Address</label><textarea name="location_address" class="form-control" rows="2"><?= e($location_address) ?></textarea></div>
</div></div>
<div class="form-card"><h5 class="section-title"><i class="fa-solid fa-align-left me-2"></i>Description &amp; Remarks</h5><div class="mb-3"><label class="form-label">Incident Description</label><textarea name="description" class="form-control" rows="4" placeholder="Enter incident description"><?= e($description) ?></textarea></div><div class="mb-3"><label class="form-label">Remarks</label><textarea name="remarks" class="form-control" rows="3" placeholder="Additional remarks"><?= e($remarks) ?></textarea></div></div>
<div class="form-card"><h5 class="section-title"><i class="fa-solid fa-images me-2"></i>Incident Images</h5><div class="mb-2"><label class="form-label">Upload Images</label><input type="file" name="incident_images[]" class="form-control" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" multiple><small class="text-muted">Allowed formats: JPG, JPEG, PNG and WEBP. Maximum 5 MB per image. You can select up to 10 images. Image reference numbers are generated automatically after registration.</small></div></div>
<div class="d-flex justify-content-between mb-5"><a href="../events/view.php?id=<?= (int)$event_id ?>" class="btn btn-secondary"><i class="fa-solid fa-arrow-left me-1"></i>Back</a><button type="submit" class="btn btn-primary px-4"><i class="fa-solid fa-floppy-disk me-1"></i>Register Incident</button></div>
</form></div>
<script>
const groupSelect=document.getElementById('group_id'),typeSelect=document.getElementById('type_id'),subtypeSelect=document.getElementById('subtype_id');
const savedType=<?= json_encode($type_id) ?>,savedSubtype=<?= json_encode($subtype_id) ?>;
async function loadTypes(groupId,selectedType=''){typeSelect.innerHTML='<option value="">Loading...</option>';subtypeSelect.innerHTML='<option value="">Select Sub Type</option>';if(!groupId){typeSelect.innerHTML='<option value="">Select Type</option>';return;}try{const response=await fetch('get_types.php?group_id='+encodeURIComponent(groupId));if(!response.ok)throw new Error('Failed to load types.');const data=await response.json();typeSelect.innerHTML='<option value="">Select Type</option>';data.forEach(item=>{const option=document.createElement('option');option.value=item.id;option.textContent=item.type_name;if(String(item.id)===String(selectedType))option.selected=true;typeSelect.appendChild(option);});if(selectedType)await loadSubtypes(selectedType,savedSubtype);}catch(error){typeSelect.innerHTML='<option value="">Unable to load types</option>';console.error(error);}}
async function loadSubtypes(typeId,selectedSubtype=''){subtypeSelect.innerHTML='<option value="">Loading...</option>';if(!typeId){subtypeSelect.innerHTML='<option value="">Select Sub Type</option>';return;}try{const response=await fetch('get_subtypes.php?type_id='+encodeURIComponent(typeId));if(!response.ok)throw new Error('Failed to load subtypes.');const data=await response.json();subtypeSelect.innerHTML='<option value="">Select Sub Type</option>';data.forEach(item=>{const option=document.createElement('option');option.value=item.id;option.textContent=item.subtype_name;if(String(item.id)===String(selectedSubtype))option.selected=true;subtypeSelect.appendChild(option);});}catch(error){subtypeSelect.innerHTML='<option value="">Unable to load subtypes</option>';console.error(error);}}
groupSelect.addEventListener('change',function(){loadTypes(this.value);});typeSelect.addEventListener('change',function(){loadSubtypes(this.value);});if(groupSelect.value)loadTypes(groupSelect.value,savedType);
</script></body></html>
