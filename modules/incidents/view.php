<?php
require_once "../../includes/auth.php";
require_once "../../config/database.php";

function e($value) { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function displayDate($value) {
    if (empty($value)) return '-';
    $timestamp = strtotime($value);
    return $timestamp ? date('d M Y', $timestamp) : $value;
}
function displayTime($value) {
    if (empty($value)) return '-';
    $timestamp = strtotime($value);
    return $timestamp ? date('h:i A', $timestamp) : $value;
}

$incident_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$incident_id || $incident_id < 1) die("Invalid Incident ID.");

$stmt = $conn->prepare("SELECT i.*, e.event_no, e.event_title, e.delegation_name,
    e.country AS event_country, e.start_date, e.end_date, e.status AS event_status,
    g.group_name, t.type_name, s.subtype_name
    FROM event_incidents i
    LEFT JOIN events e ON i.event_id=e.id
    LEFT JOIN incident_groups g ON i.group_id=g.id
    LEFT JOIN incident_types t ON i.type_id=t.id
    LEFT JOIN incident_subtypes s ON i.subtype_id=s.id
    WHERE i.id=? AND i.is_deleted=0 LIMIT 1");
if (!$stmt) { error_log("Incident View Query Error: ".$conn->error); die("Unable to load incident details."); }
$stmt->bind_param("i", $incident_id);
$stmt->execute();
$incident = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$incident) die("Incident not found.");

$image_errors = [];
$allowed_image_mimes = ['image/jpeg'=>'jpg', 'image/png'=>'png', 'image/webp'=>'webp'];
$max_image_size = 5 * 1024 * 1024;
$max_image_count = 10;

/* Create the sequence table if it has not already been created. */
$conn->query("CREATE TABLE IF NOT EXISTS incident_image_sequences (
    incident_id INT(11) NOT NULL,
    last_number INT(11) NOT NULL DEFAULT 0,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (incident_id),
    CONSTRAINT fk_incident_image_sequence_incident FOREIGN KEY (incident_id)
        REFERENCES event_incidents(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $image_errors[] = "Invalid request. Please refresh the page.";
    } else {
        $image_action = $_POST['image_action'] ?? '';
        if ($image_action === 'upload_images') {
            $validated_images = [];
            if (isset($_FILES['incident_images']) && is_array($_FILES['incident_images']['name'])) {
                $image_count = count($_FILES['incident_images']['name']);
                if ($image_count > $max_image_count) {
                    $image_errors[] = "You can upload a maximum of 10 images at a time.";
                } else {
                    $finfo = new finfo(FILEINFO_MIME_TYPE);
                    for ($i=0; $i<$image_count; $i++) {
                        $upload_error = $_FILES['incident_images']['error'][$i] ?? UPLOAD_ERR_NO_FILE;
                        if ($upload_error === UPLOAD_ERR_NO_FILE) continue;
                        if ($upload_error !== UPLOAD_ERR_OK) { $image_errors[] = "One of the images could not be uploaded."; continue; }
                        $tmp_name = $_FILES['incident_images']['tmp_name'][$i] ?? '';
                        $file_size = (int)($_FILES['incident_images']['size'][$i] ?? 0);
                        $original_name = basename((string)($_FILES['incident_images']['name'][$i] ?? ''));
                        if (!is_uploaded_file($tmp_name)) { $image_errors[] = "An invalid image upload was detected."; continue; }
                        if ($file_size <= 0 || $file_size > $max_image_size) { $image_errors[] = "Each image must be smaller than or equal to 5 MB."; continue; }
                        $mime_type = $finfo->file($tmp_name);
                        if (!isset($allowed_image_mimes[$mime_type])) { $image_errors[] = "Only JPG, JPEG, PNG and WEBP images are allowed."; continue; }
                        $validated_images[] = [
                            'tmp_name'=>$tmp_name,
                            'original_name'=>function_exists('mb_substr') ? mb_substr($original_name,0,255,'UTF-8') : substr($original_name,0,255),
                            'mime_type'=>$mime_type, 'file_size'=>$file_size,
                            'extension'=>$allowed_image_mimes[$mime_type]
                        ];
                    }
                }
            }
            if (empty($image_errors) && empty($validated_images)) $image_errors[] = "Please select at least one image.";
            if (empty($image_errors)) {
                $moved_image_paths = [];
                try {
                    $project_root = dirname(__DIR__, 2);
                    $upload_directory = $project_root.DIRECTORY_SEPARATOR.'uploads'.DIRECTORY_SEPARATOR.'incidents';
                    if (!is_dir($upload_directory) && !mkdir($upload_directory,0755,true) && !is_dir($upload_directory)) {
                        throw new Exception("Incident image upload folder could not be created.");
                    }
                    $conn->begin_transaction();
                    /* Lock the incident row so simultaneous uploads get different numbers. */
                    $lock = $conn->prepare("SELECT id,incident_no FROM event_incidents WHERE id=? AND is_deleted=0 FOR UPDATE");
                    $lock->bind_param("i", $incident_id); $lock->execute();
                    $locked_incident = $lock->get_result()->fetch_assoc(); $lock->close();
                    if (!$locked_incident) throw new Exception("Incident is no longer available.");
                    $locked_incident_no = $locked_incident['incident_no'];

                    $max_stmt = $conn->prepare("SELECT COALESCE(MAX(image_number),0) AS max_number FROM incident_attachments WHERE incident_id=?");
                    $max_stmt->bind_param("i", $incident_id); $max_stmt->execute();
                    $max_row = $max_stmt->get_result()->fetch_assoc(); $max_stmt->close();
                    $initial_number = (int)($max_row['max_number'] ?? 0);
                    $seq_insert = $conn->prepare("INSERT IGNORE INTO incident_image_sequences (incident_id,last_number) VALUES (?,?)");
                    $seq_insert->bind_param("ii", $incident_id, $initial_number); $seq_insert->execute(); $seq_insert->close();
                    $seq_lock = $conn->prepare("SELECT last_number FROM incident_image_sequences WHERE incident_id=? FOR UPDATE");
                    $seq_lock->bind_param("i", $incident_id); $seq_lock->execute();
                    $seq_row = $seq_lock->get_result()->fetch_assoc(); $seq_lock->close();
                    if (!$seq_row) throw new Exception("Image numbering sequence could not be loaded.");
                    $next_number = max((int)$seq_row['last_number'], $initial_number);

                    $image_insert = $conn->prepare("INSERT INTO incident_attachments
                        (incident_id,image_number,original_filename,stored_filename,file_path,mime_type,file_size,uploaded_by)
                        VALUES (?,?,?,?,?,?,?,?)");
                    if (!$image_insert) throw new Exception("Image database statement could not be prepared.");
                    foreach ($validated_images as $image) {
                        $next_number++;
                        $image_reference = $locked_incident_no.'-'.$next_number;
                        /* Store the exact reference in DB; physical filename must be filesystem-safe. */
                        $stored_filename = $image_reference.'.'.$image['extension'];
                        $physical_filename = preg_replace('/[^A-Za-z0-9._-]/','_',str_replace('/','_',$stored_filename));
                        $absolute_path = $upload_directory.DIRECTORY_SEPARATOR.$physical_filename;
                        $relative_path = 'uploads/incidents/'.$physical_filename;
                        if (!move_uploaded_file($image['tmp_name'],$absolute_path)) throw new Exception("An image could not be saved.");
                        $moved_image_paths[] = $absolute_path;
                        $original_filename = $image['original_name'];
                        $mime_type = $image['mime_type']; $file_size = (int)$image['file_size'];
                        $uploaded_by = (int)$_SESSION['user_id'];
                        $image_insert->bind_param("iissssii",$incident_id,$next_number,$original_filename,$stored_filename,$relative_path,$mime_type,$file_size,$uploaded_by);
                        if (!$image_insert->execute()) throw new Exception("Image information could not be saved: ".$image_insert->error);
                    }
                    $image_insert->close();
                    $seq_update = $conn->prepare("UPDATE incident_image_sequences SET last_number=? WHERE incident_id=?");
                    $seq_update->bind_param("ii",$next_number,$incident_id); $seq_update->execute(); $seq_update->close();
                    $conn->commit();
                    header("Location: view.php?id=".(int)$incident_id."&images_uploaded=1"); exit();
                } catch (Throwable $ex) {
                    $conn->rollback();
                    foreach ($moved_image_paths as $moved_path) if (is_file($moved_path)) @unlink($moved_path);
                    error_log("FDMS Incident Image Upload Error: ".$ex->getMessage());
                    $image_errors[] = "Image upload failed. Please try again.";
                }
            }
        } elseif ($image_action === 'delete_image') {
            $attachment_id = filter_input(INPUT_POST,'attachment_id',FILTER_VALIDATE_INT);
            if (!$attachment_id || $attachment_id<=0) $image_errors[] = "Invalid image selected.";
            else {
                $delete_stmt = $conn->prepare("SELECT id,file_path FROM incident_attachments WHERE id=? AND incident_id=? LIMIT 1");
                $delete_stmt->bind_param("ii",$attachment_id,$incident_id); $delete_stmt->execute();
                $attachment = $delete_stmt->get_result()->fetch_assoc(); $delete_stmt->close();
                if (!$attachment) $image_errors[] = "Image not found.";
                else {
                    $project_root = dirname(__DIR__,2);
                    $upload_root = realpath($project_root.DIRECTORY_SEPARATOR.'uploads'.DIRECTORY_SEPARATOR.'incidents');
                    $relative = str_replace(['/', '\\'],DIRECTORY_SEPARATOR,$attachment['file_path']);
                    $stored_absolute_path = realpath($project_root.DIRECTORY_SEPARATOR.ltrim($relative,DIRECTORY_SEPARATOR));
                    if ($upload_root && $stored_absolute_path && strpos(strtolower($stored_absolute_path),strtolower($upload_root.DIRECTORY_SEPARATOR))===0 && is_file($stored_absolute_path)) @unlink($stored_absolute_path);
                    $delete_stmt = $conn->prepare("DELETE FROM incident_attachments WHERE id=? AND incident_id=?");
                    $delete_stmt->bind_param("ii",$attachment_id,$incident_id); $delete_stmt->execute(); $delete_stmt->close();
                    header("Location: view.php?id=".(int)$incident_id."&image_deleted=1"); exit();
                }
            }
        } else $image_errors[] = "Unknown image action.";
    }
}

$images = [];
$image_stmt = $conn->prepare("SELECT id,image_number,original_filename,file_path,mime_type,file_size,created_at FROM incident_attachments WHERE incident_id=? ORDER BY image_number DESC,id DESC");
if ($image_stmt) {
    $image_stmt->bind_param("i",$incident_id); $image_stmt->execute(); $image_result=$image_stmt->get_result();
    while ($row=$image_result->fetch_assoc()) $images[]=$row;
    $image_stmt->close();
}
$status_classes=['Draft'=>'bg-warning text-dark','Recorded'=>'bg-primary','Verified'=>'bg-success','Archived'=>'bg-secondary'];
$status_class=$status_classes[$incident['status']]??'bg-secondary';
$location_parts=array_filter([$incident['location_name'],$incident['location_city'],$incident['location_district'],$incident['location_country']]);
$location_summary=!empty($location_parts)?implode(', ',array_unique($location_parts)):'-';
?>
<!DOCTYPE html>
<html lang="en"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= e($incident['incident_no']) ?> | FDMS</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
<style>
body{background:#f4f7fe;color:#2b3674;font-family:Arial,sans-serif}.page-title{font-weight:700;color:#2b3674}.section-card{border:0;border-radius:14px;box-shadow:0 4px 15px rgba(0,0,0,.05);overflow:hidden}.section-card>.card-header{background:#fff;border-bottom:1px solid #edf0f5;padding:18px 22px}.section-card>.card-body{padding:24px}.detail-label{display:block;font-size:12px;font-weight:700;color:#8a94a6;margin-bottom:6px;text-transform:uppercase;letter-spacing:.4px}.detail-value{font-size:15px;font-weight:600;color:#2b3674;overflow-wrap:anywhere}.event-number,.incident-number{font-size:20px;font-weight:700;color:#4318ff;overflow-wrap:anywhere}.description-box{background:#f8f9fc;padding:18px;border-radius:9px;color:#344767;min-height:50px;line-height:1.7;overflow-wrap:anywhere}.detail-icon{color:#4318ff;margin-right:8px}.btn-primary{background:#4318ff;border-color:#4318ff}.btn-primary:hover{background:#3210d8;border-color:#3210d8}.incident-image-card{border:1px solid #edf0f5;border-radius:12px;overflow:hidden;height:100%;background:#fff}.incident-image-preview{width:100%;height:190px;object-fit:cover;display:block;background:#f8f9fc}.incident-image-name{overflow-wrap:anywhere;font-size:13px;font-weight:600}@media(max-width:576px){.section-card>.card-body{padding:17px}.section-card>.card-header{padding:16px}}
</style></head><body>
<div class="container-fluid py-4">
<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4"><div><h3 class="page-title mb-1"><i class="fa-solid fa-calendar-check me-2"></i>Event &amp; Incident Details</h3><div class="text-muted">Foreign Delegation Management System</div></div><a href="../events/view.php?id=<?= (int)$incident['event_id'] ?>" class="btn btn-outline-secondary"><i class="fa-solid fa-arrow-left me-1"></i>Back to Event</a></div>
<?php if(isset($_GET['updated'])&&$_GET['updated']==='1'): ?><div class="alert alert-success alert-dismissible fade show"><i class="fa-solid fa-circle-check me-2"></i><strong>Success!</strong> Incident updated successfully.<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>
<?php if(isset($_GET['images_uploaded'])&&$_GET['images_uploaded']==='1'): ?><div class="alert alert-success alert-dismissible fade show"><i class="fa-solid fa-circle-check me-2"></i>Incident images uploaded successfully.<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>
<?php if(isset($_GET['image_deleted'])&&$_GET['image_deleted']==='1'): ?><div class="alert alert-success alert-dismissible fade show"><i class="fa-solid fa-circle-check me-2"></i>Incident image deleted successfully.<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>
<?php if(!empty($image_errors)): ?><div class="alert alert-danger"><strong>Image operation failed:</strong><ul class="mb-0 mt-2"><?php foreach($image_errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul></div><?php endif; ?>

<div class="card section-card mb-4"><div class="card-header"><h5 class="mb-0 fw-bold"><i class="fa-solid fa-calendar-check me-2 text-primary"></i>Event Information</h5></div><div class="card-body"><div class="row g-4">
<div class="col-md-6 col-lg-3"><span class="detail-label">Event Number</span><div class="event-number"><?= e($incident['event_no']??'-') ?></div></div>
<div class="col-md-6 col-lg-3"><span class="detail-label">Event Status</span><span class="badge bg-primary px-3 py-2"><?= e($incident['event_status']??'-') ?></span></div>
<div class="col-md-6 col-lg-3"><span class="detail-label">Event Title</span><div class="detail-value"><?= e($incident['event_title']??'-') ?></div></div>
<div class="col-md-6 col-lg-3"><span class="detail-label">Delegation / Visitor</span><div class="detail-value"><?= e($incident['delegation_name']??'-') ?></div></div>
<div class="col-md-6"><span class="detail-label">Country</span><div class="detail-value"><?= e($incident['event_country']??'-') ?></div></div>
<div class="col-md-6"><span class="detail-label">Event Period</span><div class="detail-value"><?= e(displayDate($incident['start_date'])) ?> <span class="text-muted mx-1">to</span> <?= e(displayDate($incident['end_date'])) ?></div></div>
</div></div></div>

<div class="card section-card mb-4"><div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2"><h5 class="mb-0 fw-bold"><i class="fa-solid fa-file-lines me-2 text-primary"></i>Incident Information</h5><span class="badge <?= e($status_class) ?> px-3 py-2"><?= e($incident['status']) ?></span></div><div class="card-body"><div class="row g-4">
<div class="col-md-6"><span class="detail-label">Incident Number</span><div class="incident-number"><?= e($incident['incident_no']) ?></div></div>
<div class="col-md-6"><span class="detail-label">Incident Status</span><span class="badge <?= e($status_class) ?> px-3 py-2"><?= e($incident['status']) ?></span></div>
<div class="col-12"><span class="detail-label">Incident Title</span><div class="detail-value fs-5"><?= e($incident['incident_title']) ?></div></div>
<div class="col-md-6"><span class="detail-label">Incident Date</span><div class="detail-value"><i class="fa-regular fa-calendar detail-icon"></i><?= e(displayDate($incident['incident_date'])) ?></div></div>
<div class="col-md-6"><span class="detail-label">Incident Time</span><div class="detail-value"><i class="fa-regular fa-clock detail-icon"></i><?= e(displayTime($incident['incident_time'])) ?></div></div>
</div></div></div>

<div class="card section-card mb-4"><div class="card-header"><h5 class="mb-0 fw-bold"><i class="fa-solid fa-sitemap me-2 text-primary"></i>Incident Classification</h5></div><div class="card-body"><div class="row g-4">
<div class="col-md-4"><span class="detail-label">Group</span><div class="detail-value"><?= e($incident['group_name']??'-') ?></div></div><div class="col-md-4"><span class="detail-label">Type</span><div class="detail-value"><?= e($incident['type_name']??'-') ?></div></div><div class="col-md-4"><span class="detail-label">Sub Type</span><div class="detail-value"><?= e($incident['subtype_name']??'-') ?></div></div>
</div></div></div>

<div class="card section-card mb-4"><div class="card-header"><h5 class="mb-0 fw-bold"><i class="fa-solid fa-map-location-dot me-2 text-primary"></i>Incident Location</h5></div><div class="card-body"><div class="row g-4">
<div class="col-md-6"><span class="detail-label">Country</span><div class="detail-value"><?= e($incident['location_country']?:'-') ?></div></div><div class="col-md-6"><span class="detail-label">District</span><div class="detail-value"><?= e($incident['location_district']?:'-') ?></div></div><div class="col-md-6"><span class="detail-label">City / Town</span><div class="detail-value"><?= e($incident['location_city']?:'-') ?></div></div><div class="col-md-6"><span class="detail-label">Location Name</span><div class="detail-value"><?= e($incident['location_name']?:'-') ?></div></div>
<div class="col-12"><span class="detail-label">Location Summary</span><div class="detail-value"><i class="fa-solid fa-location-dot detail-icon"></i><?= e($location_summary) ?></div></div><div class="col-12"><span class="detail-label">Full Address</span><div class="description-box"><?= nl2br(e($incident['location_address']?:'No address provided.')) ?></div></div>
</div></div></div>

<div class="card section-card mb-4"><div class="card-header"><h5 class="mb-0 fw-bold"><i class="fa-solid fa-align-left me-2 text-primary"></i>Description &amp; Remarks</h5></div><div class="card-body"><div class="mb-4"><span class="detail-label">Incident Description</span><div class="description-box"><?= nl2br(e($incident['description']?:'No description provided.')) ?></div></div><div><span class="detail-label">Remarks</span><div class="description-box"><?= nl2br(e($incident['remarks']?:'No remarks provided.')) ?></div></div></div></div>

<div class="card section-card mb-4"><div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2"><h5 class="mb-0 fw-bold"><i class="fa-solid fa-images me-2 text-primary"></i>Incident Images</h5><span class="badge bg-primary px-3 py-2"><?= count($images) ?> Image<?= count($images)===1?'':'s' ?></span></div><div class="card-body">
<form method="POST" enctype="multipart/form-data" class="mb-4"><input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>"><input type="hidden" name="image_action" value="upload_images"><div class="row align-items-end g-3"><div class="col-lg-9"><label class="form-label fw-semibold">Add Incident Images</label><input type="file" name="incident_images[]" class="form-control" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" multiple required><small class="text-muted">JPG, JPEG, PNG and WEBP only. Maximum 5 MB per image; up to 10 images per upload.</small></div><div class="col-lg-3"><button type="submit" class="btn btn-primary w-100"><i class="fa-solid fa-upload me-1"></i>Upload Images</button></div></div></form><hr>
<?php if(empty($images)): ?><div class="text-center text-muted py-4"><i class="fa-regular fa-image fa-3x mb-3"></i><p class="mb-0">No images have been uploaded for this incident.</p></div><?php else: ?><div class="row g-3">
<?php foreach($images as $image): $image_url='../../'.ltrim($image['file_path'],'/\\'); $image_size=$image['file_size']?number_format(((int)$image['file_size'])/1024,1).' KB':''; $image_reference=$incident['incident_no'].'-'.(int)$image['image_number']; ?>
<div class="col-sm-6 col-lg-4 col-xl-3"><div class="incident-image-card"><a href="<?= e($image_url) ?>" target="_blank" rel="noopener"><img src="<?= e($image_url) ?>" alt="<?= e($image['original_filename']) ?>" class="incident-image-preview" loading="lazy"></a><div class="p-3"><div class="fw-bold text-primary mb-1" style="overflow-wrap:anywhere;"><?= e($image_reference) ?></div><div class="incident-image-name mb-1"><?= e($image['original_filename']) ?></div><small class="text-muted d-block mb-3"><?= e($image_size) ?><?php if(!empty($image['created_at'])): ?> · <?= e(date('d M Y',strtotime($image['created_at']))) ?><?php endif; ?></small><div class="d-flex gap-2"><a href="<?= e($image_url) ?>" class="btn btn-sm btn-outline-primary flex-grow-1" download="<?= e($image['original_filename']) ?>"><i class="fa-solid fa-download me-1"></i>Download</a><form method="POST" onsubmit="return confirm('Are you sure you want to delete this image?');"><input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>"><input type="hidden" name="image_action" value="delete_image"><input type="hidden" name="attachment_id" value="<?= (int)$image['id'] ?>"><button type="submit" class="btn btn-sm btn-outline-danger" title="Delete image"><i class="fa-solid fa-trash"></i></button></form></div></div></div></div>
<?php endforeach; ?></div><?php endif; ?>
</div></div>

<div class="d-flex justify-content-between flex-wrap gap-2 mb-4"><a href="../events/view.php?id=<?= (int)$incident['event_id'] ?>" class="btn btn-outline-secondary"><i class="fa-solid fa-arrow-left me-1"></i>Back to Event</a><div class="d-flex gap-2"><a href="edit.php?id=<?= (int)$incident['id'] ?>" class="btn btn-warning"><i class="fa-solid fa-pen-to-square me-1"></i>Edit Incident</a><a href="create.php?event_id=<?= (int)$incident['event_id'] ?>" class="btn btn-primary"><i class="fa-solid fa-plus me-1"></i>Add Another Incident</a></div></div>
</div><script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script></body></html>
