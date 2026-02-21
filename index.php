<?php
// ---------------------------------------------------
// PHP BACKEND: HANDLER
// ---------------------------------------------------

 $uploadDir = __DIR__ . '/uploads/';
 $allowedTypes = ['image/jpeg', 'image/png', 'image/gif'];

// Create directory if missing
if (!is_dir($uploadDir)) mkdir($uploadDir, 0777, true);

// 1. DOWNLOAD REQUEST
if (isset($_GET['action']) && $_GET['action'] === 'download' && isset($_GET['id'])) {
    $file = $uploadDir . basename($_GET['id']);
    if (file_exists($file)) {
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . basename($file) . '"');
        readfile($file);
        exit;
    }
}

// 2. AJAX POST REQUESTS
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    // Clean any accidental output before JSON
    if(ob_get_level()) ob_clean();
    header('Content-Type: application/json');
    
    // A. UPLOAD
    if ($_POST['action'] === 'upload') {
        $results = [];
        // Handle both single and multiple files
        $files = $_FILES['files'] ?? $_FILES;
        
        // Normalize array structure for single file uploads
        if (!is_array($files['name'])) {
            $files = [
                'name' => [$files['name']],
                'type' => [$files['type']],
                'tmp_name' => [$files['tmp_name']],
                'error' => [$files['error']],
                'size' => [$files['size']]
            ];
        }

        for ($i = 0; $i < count($files['name']); $i++) {
            if ($files['error'][$i] === 0 && in_array($files['type'][$i], $allowedTypes)) {
                $ext = pathinfo($files['name'][$i], PATHINFO_EXTENSION);
                $uniqueName = 'img_' . uniqid() . '.' . $ext;
                $destination = $uploadDir . $uniqueName;
                if (move_uploaded_file($files['tmp_name'][$i], $destination)) {
                    $results[] = ['id' => $uniqueName, 'filename' => 'uploads/' . $uniqueName];
                }
            }
        }
        echo json_encode(['success' => true, 'images' => $results]);
        exit;
    }

    // B. DELETE
    if ($_POST['action'] === 'delete') {
        $ids = json_decode($_POST['ids'] ?? '[]');
        foreach ($ids as $id) {
            $safeId = basename($id); 
            $file = $uploadDir . $safeId;
            if (file_exists($file)) unlink($file);
        }
        echo json_encode(['success' => true]);
        exit;
    }

    // C. PROCESS (EDIT/SAVE)
    if ($_POST['action'] === 'process') {
        $srcId = basename($_POST['src'] ?? '');
        $srcPath = $uploadDir . $srcId;
        
        if (!file_exists($srcPath)) {
            echo json_encode(['success' => false, 'error' => 'File not found']);
            exit;
        }

        $imgInfo = @getimagesize($srcPath);
        if (!$imgInfo) {
             echo json_encode(['success' => false, 'error' => 'Invalid image']);
             exit;
        }
        
        $mime = $imgInfo['mime'];
        switch ($mime) {
            case 'image/jpeg': $image = imagecreatefromjpeg($srcPath); break;
            case 'image/png':  $image = imagecreatefrompng($srcPath); break;
            case 'image/gif':  $image = imagecreatefromgif($srcPath); break;
            default: exit(json_encode(['success' => false, 'error' => 'Unsupported type']));
        }

        // 1. CROP
        if (isset($_POST['crop']) && !empty($_POST['crop'])) {
            $c = json_decode($_POST['crop'], true);
            if ($c['w'] > 0 && $c['h'] > 0) {
                $cropped = @imagecrop($image, ['x' => $c['x'], 'y' => $c['y'], 'width' => $c['w'], 'height' => $c['h']]);
                if ($cropped !== false) { 
                    imagedestroy($image);
                    $image = $cropped; 
                }
            }
        }

        // 2. RESIZE
        $newW = intval($_POST['width'] ?? 0);
        $newH = intval($_POST['height'] ?? 0);
        $origW = imagesx($image);
        $origH = imagesy($image);

        if ($newW > 0 && $newH > 0 && ($newW !== $origW || $newH !== $origH)) {
            $resized = imagecreatetruecolor($newW, $newH);
            imagealphablending($resized, false);
            imagesavealpha($resized, true);
            $transparent = imagecolorallocatealpha($resized, 255, 255, 255, 127);
            imagefilledrectangle($resized, 0, 0, $newW, $newH, $transparent);
            imagecopyresampled($resized, $image, 0, 0, 0, 0, $newW, $newH, $origW, $origH);
            imagedestroy($image);
            $image = $resized;
        }

        // 3. ROTATE & FLIP
        $rotate = intval($_POST['rotate'] ?? 0);
        if ($rotate !== 0) {
            $transColor = imagecolorallocatealpha($image, 0, 0, 0, 127);
            $image = imagerotate($image, -$rotate, $transColor);
        }
        if (($_POST['flipH'] ?? 'false') === 'true') imageflip($image, IMG_FLIP_HORIZONTAL);
        if (($_POST['flipV'] ?? 'false') === 'true') imageflip($image, IMG_FLIP_VERTICAL);

        // 4. FILTERS
        $bri = (intval($_POST['brightness'] ?? 100) - 100) * 2.55;
        imagefilter($image, IMG_FILTER_BRIGHTNESS, $bri);
        $con = (intval($_POST['contrast'] ?? 100) - 100);
        imagefilter($image, IMG_FILTER_CONTRAST, $con);
        $sat = (intval($_POST['saturation'] ?? 100) - 100);
        imagefilter($image, IMG_FILTER_SATURATE, $sat);

        // 5. WATERMARK
        if (!empty($_POST['wm_text'])) {
            $wmText = $_POST['wm_text'];
            $wmSize = intval($_POST['wm_size'] ?? 3);
            $wmColor = $_POST['wm_color'] ?? '#ffffff';
            $wmPosition = $_POST['wm_position'] ?? 'mc';
            
            $hex = str_replace('#', '', $wmColor);
            list($r, $g, $b) = sscanf($hex, "%02x%02x%02x");
            
            $opacity = intval($_POST['wm_opacity'] ?? 70);
            $alpha = 127 - (int)(127 * ($opacity / 100));
            $color = imagecolorallocatealpha($image, $r, $g, $b, $alpha);
            
            $fontWidth = imagefontwidth($wmSize) * strlen($wmText);
            $fontHeight = imagefontheight($wmSize);
            $imgW = imagesx($image);
            $imgH = imagesy($image);
            $padding = 20;

            $x = $padding;
            $y = $padding + $fontHeight;

            switch ($wmPosition) {
                case 'tl': $x = $padding; $y = $padding + $fontHeight; break;
                case 'tc': $x = ($imgW / 2) - ($fontWidth / 2); $y = $padding + $fontHeight; break;
                case 'tr': $x = $imgW - $fontWidth - $padding; $y = $padding + $fontHeight; break;
                case 'ml': $x = $padding; $y = ($imgH / 2) + ($fontHeight / 2); break;
                case 'mc': $x = ($imgW / 2) - ($fontWidth / 2); $y = ($imgH / 2) + ($fontHeight / 2); break;
                case 'mr': $x = $imgW - $fontWidth - $padding; $y = ($imgH / 2) + ($fontHeight / 2); break;
                case 'bl': $x = $padding; $y = $imgH - $padding; break;
                case 'bc': $x = ($imgW / 2) - ($fontWidth / 2); $y = $imgH - $padding; break;
                case 'br': $x = $imgW - $fontWidth - $padding; $y = $imgH - $padding; break;
            }
            
            imagestring($image, $wmSize, (int)$x, (int)$y - $fontHeight, $wmText, $color);
        }

        // 6. SAVE
        $saveMode = $_POST['saveMode'] ?? 'copy';
        $finalFilename = $srcId;
        $finalPath = $srcPath;

        if ($saveMode === 'copy') {
            $ext = pathinfo($srcId, PATHINFO_EXTENSION);
            $finalFilename = 'img_' . uniqid() . '.' . $ext;
            $finalPath = $uploadDir . $finalFilename;
        }

        $success = false;
        switch ($mime) {
            case 'image/jpeg': $success = imagejpeg($image, $finalPath, 90); break;
            case 'image/png':  $success = imagepng($image, $finalPath, 9); break;
            case 'image/gif':  $success = imagegif($image, $finalPath); break;
        }
        
        // CAPTURE DIMENSIONS BEFORE DESTROYING
        $finalW = imagesx($image);
        $finalH = imagesy($image);
        
        imagedestroy($image);
        
        echo json_encode([
            'success' => $success, 
            'newSrc' => 'uploads/' . $finalFilename,
            'savedId' => $finalFilename,
            'newWidth' => $finalW, 
            'newHeight' => $finalH
        ]);
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pro Studio</title>
    <style>
        :root {
            --bg-dark: #0f172a; --bg-panel: #1e293b; --primary: #6366f1; --primary-hover: #4f46e5;
            --success: #10b981; --danger: #ef4444; --text-main: #f1f5f9; --text-muted: #94a3b8;
            --border: #334155;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Segoe UI', system-ui, sans-serif; }
        body { background-color: var(--bg-dark); color: var(--text-main); height: 100vh; overflow: hidden; display: flex; flex-direction: column; }

        /* Header */
        header { height: 60px; background: var(--bg-panel); border-bottom: 1px solid var(--border); display: flex; justify-content: space-between; align-items: center; padding: 0 2rem; z-index: 50; }
        h1 { font-size: 1.2rem; font-weight: 700; display: flex; align-items: center; gap: 10px; color: white; }
        .header-actions { display: flex; gap: 10px; align-items: center; }

        /* Buttons */
        .btn { padding: 0.5rem 1rem; border: none; border-radius: 6px; cursor: pointer; font-weight: 600; font-size: 0.85rem; display: inline-flex; align-items: center; gap: 6px; transition: 0.2s; color: white; background: var(--primary); text-decoration: none; }
        .btn:hover { filter: brightness(1.1); }
        .btn:disabled { opacity: 0.4; cursor: not-allowed; }
        .btn-danger { background: var(--danger); }
        .btn-success { background: var(--success); }
        .btn-outline { background: transparent; border: 1px solid var(--border); color: var(--text-muted); }
        .btn-outline:hover:not(:disabled) { border-color: var(--primary); color: var(--primary); }
        .btn-sm { padding: 4px 8px; font-size: 0.75rem; }

        /* Layout */
        #app-container { flex: 1; position: relative; width: 100%; height: calc(100vh - 60px); }
        .view-section { position: absolute; inset: 0; opacity: 0; visibility: hidden; transition: opacity 0.3s; display: flex; }
        .view-section.active { opacity: 1; visibility: visible; z-index: 10; }

        /* Library Grid */
        #library-view { flex-direction: column; }
        .grid-toolbar { padding: 1rem 2rem; display: flex; justify-content: space-between; align-items: center; background: var(--bg-panel); border-bottom: 1px solid var(--border); }
        .gallery-grid { flex: 1; overflow-y: auto; padding: 2rem; display: grid; grid-template-columns: repeat(auto-fill, minmax(250px, 1fr)); gap: 1.5rem; align-content: start; }
        
        .card { background: var(--bg-panel); border-radius: 8px; overflow: hidden; position: relative; border: 1px solid var(--border); transition: transform 0.2s, box-shadow 0.2s; cursor: pointer; height: 250px; display: flex; flex-direction: column; }
        .card:hover { transform: translateY(-4px); border-color: var(--primary); box-shadow: 0 10px 20px rgba(0,0,0,0.2); }
        .card img { width: 100%; height: 100%; object-fit: cover; display: block; flex: 1; pointer-events: none;}
        .card.selected { border-color: var(--primary); box-shadow: 0 0 0 2px var(--primary); }
        .card-overlay { position: absolute; bottom: 0; left: 0; width: 100%; background: rgba(15, 23, 42, 0.8); padding: 10px; display: flex; justify-content: flex-end; gap: 8px; transform: translateY(100%); transition: 0.2s; }
        .card:hover .card-overlay { transform: translateY(0); }

        /* Editor */
        #editor-view { flex-direction: row; }
        .editor-sidebar { width: 80px; background: var(--bg-dark); border-right: 1px solid var(--border); overflow-y: auto; flex-shrink: 0; }
        .thumb-item { width: 100%; height: 80px; cursor: pointer; border-bottom: 1px solid var(--border); overflow: hidden; opacity: 0.5; display:flex; align-items:center; justify-content:center; }
        .thumb-item:hover, .thumb-item.active { opacity: 1; background: var(--bg-panel); }
        .thumb-item img { width: 100%; height: 100%; object-fit: cover; }

        .stage-area { flex: 1; display: flex; position: relative; background: #000; background-image: linear-gradient(45deg, #1a1a1a 25%, transparent 25%), linear-gradient(-45deg, #1a1a1a 25%, transparent 25%), linear-gradient(45deg, transparent 75%, #1a1a1a 75%), linear-gradient(-45deg, transparent 75%, #1a1a1a 75%); background-size: 20px 20px; background-position: 0 0, 0 10px, 10px -10px, -10px 0px; }
        .canvas-container { flex: 1; display: flex; justify-content: center; align-items: center; overflow: hidden; padding: 20px; }
        
        .img-wrapper { position: relative; max-width: 100%; max-height: 100%; display: flex; box-shadow: 0 20px 50px rgba(0,0,0,0.5); }
        .preview-container { position: relative; display: inline-block; }
        #stage-img { max-width: 100%; max-height: 85vh; object-fit: contain; display: block; transition: filter 0.1s; }
        #wm-canvas { position: absolute; top:0; left:0; width: 100%; height: 100%; pointer-events: none; z-index: 10; }
        
        /* Crop UI */
        #crop-box { position: absolute; border: 2px dashed var(--primary); background: rgba(99, 102, 241, 0.2); cursor: move; display: none; box-shadow: 0 0 0 9999px rgba(0, 0, 0, 0.5); z-index: 20; }
        #crop-box.active { display: block; }
        .crop-handle { position: absolute; width: 10px; height: 10px; background: white; border: 1px solid var(--primary); }
        .handle-nw { top: -5px; left: -5px; cursor: nw-resize; } .handle-ne { top: -5px; right: -5px; cursor: ne-resize; }
        .handle-sw { bottom: -5px; left: -5px; cursor: sw-resize; } .handle-se { bottom: -5px; right: -5px; cursor: se-resize; }

        /* Controls Panel */
        .editor-panel { width: 360px; background: var(--bg-panel); border-left: 1px solid var(--border); display: flex; flex-direction: column; z-index: 20; }
        .panel-header { padding: 1rem; border-bottom: 1px solid var(--border); display: flex; justify-content: space-between; }
        .panel-content { flex: 1; overflow-y: auto; padding: 1.5rem; display: flex; flex-direction: column; gap: 1.5rem; }
        .control-group { display: flex; flex-direction: column; gap: 8px; }
        .control-group label { font-size: 0.8rem; font-weight: 600; color: var(--text-muted); display: flex; justify-content: space-between; }
        
        input[type="range"] { width: 100%; cursor: pointer; }
        input[type="text"], input[type="number"], select { width: 100%; background: var(--bg-dark); border: 1px solid var(--border); color: white; padding: 8px; border-radius: 4px; }
        
        .input-row { display: flex; gap: 10px; align-items: center; }
        .color-input-wrapper { display: flex; align-items: center; gap: 10px; background: var(--bg-dark); padding: 5px; border-radius: 4px; border: 1px solid var(--border); }
        input[type="color"] { -webkit-appearance: none; border: none; width: 30px; height: 30px; cursor: pointer; background: none; }
        input[type="color"]::-webkit-color-swatch-wrapper { padding: 0; } input[type="color"]::-webkit-color-swatch { border: none; border-radius: 4px; }
        
        /* Watermark Position Grid */
        .wm-position-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 5px; margin-top: 5px; }
        .wm-pos-btn { background: var(--bg-dark); border: 1px solid var(--border); color: var(--text-muted); padding: 8px; border-radius: 4px; cursor: pointer; font-size: 0.8rem; display:flex; align-items:center; justify-content:center; }
        .wm-pos-btn:hover { border-color: var(--primary); color: white; }
        .wm-pos-btn.active { background: var(--primary); border-color: var(--primary); color: white; }

        .btn-row { display: flex; gap: 8px; } .btn-row .btn { flex: 1; }
        .panel-footer { padding: 1.5rem; border-top: 1px solid var(--border); display: flex; flex-direction: column; gap: 10px; background: rgba(15,23,42,0.5); }

        /* Utils */
        #toast { position: fixed; bottom: 30px; left: 50%; transform: translateX(-50%) translateY(100px); background: #10b981; color: white; padding: 10px 24px; border-radius: 50px; z-index: 200; transition: 0.3s; }
        #toast.show { transform: translateX(-50%) translateY(0); } #toast.error { background: var(--danger); }
        #global-drop-zone { position: fixed; inset: 0; background: rgba(99, 102, 241, 0.9); z-index: 1000; display: none; justify-content: center; align-items: center; color: white; font-size: 2rem; pointer-events: none; }
        #global-drop-zone.active { display: flex; }

        @media (max-width: 900px) {
            #editor-view { flex-direction: column; }
            .editor-panel { width: 100%; height: 45%; border-left: none; border-top: 1px solid var(--border); }
            .editor-sidebar { width: 60px; }
        }
    </style>
</head>
<body>
    <header>
        <h1>
            <svg width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"></rect><circle cx="8.5" cy="8.5" r="1.5"></circle><polyline points="21 15 16 10 5 21"></polyline></svg>
            <span>PRO STUDIO</span>
        </h1>
        <div class="header-actions">
            <div id="history-controls" style="display:none; gap:5px;">
                <button class="btn btn-outline btn-sm" id="btn-undo" onclick="undo()" disabled>↩ Undo</button>
                <button class="btn btn-outline btn-sm" id="btn-redo" onclick="redo()" disabled>Redo ↪</button>
            </div>
            <label class="btn btn-primary">
                <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="17 8 12 3 7 8"></polyline><line x1="12" y1="3" x2="12" y2="15"></line></svg>
                Upload
                <input type="file" hidden accept="image/*" multiple id="file-input">
            </label>
        </div>
    </header>

    <div id="app-container">
        <section id="library-view" class="view-section active">
            <div class="grid-area" style="display:flex; flex-direction:column; flex:1;">
                <div class="grid-toolbar">
                    <h3>My Library</h3>
                    <button class="btn btn-danger btn-sm" id="btn-delete-all" style="display:none;">Delete Selected</button>
                </div>
                <div id="gallery-grid" class="gallery-grid">
                    <?php
                    $files = glob($uploadDir . '*.{jpg,jpeg,png,gif}', GLOB_BRACE);
                    if (count($files) > 0) {
                        foreach ($files as $file) {
                            $filename = basename($file);
                            $src = 'uploads/' . $filename;
                            echo '<div class="card" data-id="' . $filename . '">
                                    <img src="' . $src . '" loading="lazy">
                                    <div class="card-overlay">
                                        <button class="btn btn-success btn-sm btn-download">↓</button>
                                        <button class="btn btn-primary btn-sm btn-edit">Edit</button>
                                        <button class="btn btn-danger btn-sm btn-del-single">🗑️</button>
                                    </div>
                                  </div>';
                        }
                    } else {
                        echo '<div id="placeholder-empty" style="color:var(--text-muted); text-align:center; width:100%; padding: 4rem 0;">No images found. Upload to start.</div>';
                    }
                    ?>
                </div>
            </div>
        </section>

        <section id="editor-view" class="view-section">
            <aside class="editor-sidebar" id="sidebar-list"></aside>

            <div class="stage-area">
                <div class="canvas-container">
                    <div class="img-wrapper" id="img-wrapper">
                        <div class="preview-container">
                            <img id="stage-img" src="" alt="Editing">
                            <canvas id="wm-canvas"></canvas>
                        </div>
                        <div id="crop-box">
                            <div class="crop-handle handle-nw"></div>
                            <div class="crop-handle handle-ne"></div>
                            <div class="crop-handle handle-sw"></div>
                            <div class="crop-handle handle-se"></div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="editor-panel">
                <div class="panel-header">
                    <span class="panel-title">Adjustments</span>
                    <button class="btn btn-outline btn-sm" onclick="switchView('library')">✕ Close</button>
                </div>

                <div class="panel-content">
                    <div class="control-group">
                        <label>Transform</label>
                        <div class="btn-row">
                            <button class="btn btn-outline btn-sm" onclick="applyTransform('rotate', -90)">↺</button>
                            <button class="btn btn-outline btn-sm" onclick="applyTransform('rotate', 90)">↻</button>
                            <button class="btn btn-outline btn-sm" onclick="applyTransform('flip', 'h')">H Flip</button>
                            <button class="btn btn-outline btn-sm" onclick="applyTransform('flip', 'v')">V Flip</button>
                        </div>
                    </div>

                    <div class="control-group">
                        <label>Crop Image</label>
                        <button class="btn btn-outline" style="width:100%" onclick="toggleCropMode()" id="btn-crop-toggle">Start Cropping</button>
                        <div id="crop-controls" style="display:none; margin-top:10px;">
                            <div style="display:flex; gap:5px; flex-wrap:wrap;">
                                <button class="btn btn-outline btn-sm" onclick="setCropAspect(0)">Free</button>
                                <button class="btn btn-outline btn-sm" onclick="setCropAspect(1)">1:1</button>
                            </div>
                            <div class="btn-row" style="margin-top:10px;">
                                <button class="btn btn-danger btn-sm" onclick="toggleCropMode()">Cancel</button>
                                <button class="btn btn-success btn-sm" onclick="applyCrop()">Apply</button>
                            </div>
                        </div>
                    </div>

                    <hr style="border-color:var(--border)">

                    <div class="control-group">
                        <label>Brightness <span id="val-brightness">100%</span></label>
                        <input type="range" id="inp-brightness" min="0" max="200" value="100" oninput="updateFilter('brightness', this.value)">
                    </div>
                    <div class="control-group">
                        <label>Contrast <span id="val-contrast">100%</span></label>
                        <input type="range" id="inp-contrast" min="0" max="200" value="100" oninput="updateFilter('contrast', this.value)">
                    </div>
                    <div class="control-group">
                        <label>Saturation <span id="val-saturation">100%</span></label>
                        <input type="range" id="inp-saturation" min="0" max="200" value="100" oninput="updateFilter('saturation', this.value)">
                    </div>

                    <hr style="border-color:var(--border)">

                    <div class="control-group">
                        <label>Output Size (px)</label>
                        <div class="input-row">
                            <input type="number" id="edit-width" placeholder="W" oninput="handleResizeInput('w')">
                            <button class="btn btn-sm btn-outline" id="lock-aspect" onclick="toggleAspectLock()">🔒</button>
                            <input type="number" id="edit-height" placeholder="H" oninput="handleResizeInput('h')">
                        </div>
                    </div>
                    
                    <div class="control-group">
                        <label>Watermark</label>
                        <input type="text" id="wm-text" placeholder="Type text to add watermark" oninput="updateWatermarkPreview()">
                        <div class="wm-position-grid">
                            <button class="wm-pos-btn" onclick="setWmPosition('tl')" data-pos="tl">↖</button>
                            <button class="wm-pos-btn" onclick="setWmPosition('tc')" data-pos="tc">↑</button>
                            <button class="wm-pos-btn" onclick="setWmPosition('tr')" data-pos="tr">↗</button>
                            <button class="wm-pos-btn" onclick="setWmPosition('ml')" data-pos="ml">←</button>
                            <button class="wm-pos-btn active" onclick="setWmPosition('mc')" data-pos="mc">●</button>
                            <button class="wm-pos-btn" onclick="setWmPosition('mr')" data-pos="mr">→</button>
                            <button class="wm-pos-btn" onclick="setWmPosition('bl')" data-pos="bl">↙</button>
                            <button class="wm-pos-btn" onclick="setWmPosition('bc')" data-pos="bc">↓</button>
                            <button class="wm-pos-btn" onclick="setWmPosition('br')" data-pos="br">↘</button>
                        </div>
                        <div style="display:flex; gap:10px; margin-top:8px; align-items:center;">
                            <div class="color-input-wrapper" title="Color">
                                <input type="color" id="wm-color" value="#ffffff" oninput="updateWatermarkPreview()">
                            </div>
                            <select id="wm-size" onchange="updateWatermarkPreview()">
                                <option value="2">Small</option>
                                <option value="3" selected>Medium</option>
                                <option value="5">Large</option>
                            </select>
                            <input type="range" id="wm-opacity" min="0" max="100" value="70" title="Opacity" style="flex:1;" oninput="updateWatermarkPreview()">
                        </div>
                    </div>
                </div>

                <div class="panel-footer">
                    <div class="btn-row">
                        <button class="btn btn-success" onclick="saveImage('overwrite')">Update Original</button>
                        <button class="btn btn-primary" onclick="saveImage('copy')">Save Copy</button>
                    </div>
                </div>
            </div>
        </section>
    </div>

    <div id="global-drop-zone">Drop Images to Upload</div>
    <div id="toast">Message</div>

    <script>
        // --- STATE MANAGEMENT ---
        let history = []; 
        let historyIndex = -1; 
        const maxHistory = 20;
        let currentEditId = null;
        
        let state = { 
            brightness: 100, contrast: 100, saturation: 100, 
            rotate: 0, flipH: false, flipV: false, crop: null, 
            wmText: '', wmColor: '#ffffff', wmOpacity: 70, 
            wmSize: 3, wmPosition: 'mc' 
        };
        
        let aspectRatioLocked = true; 
        let originalAspectRatio = 1; 
        let cropModeActive = false;

        document.addEventListener('DOMContentLoaded', () => { 
            initUploader(); 
            initGallery(); 
            initDragDrop(); 
        });

        // --- HISTORY LOGIC ---
        function saveState(actionName = 'Edit') { 
            if (historyIndex < history.length - 1) history = history.slice(0, historyIndex + 1); 
            const snapshot = JSON.parse(JSON.stringify(state)); 
            history.push({ state: snapshot, name: actionName }); 
            if (history.length > maxHistory) history.shift(); 
            else historyIndex++; 
            updateHistoryButtons(); 
        }
        
        function undo() { if (historyIndex > 0) { historyIndex--; restoreState(history[historyIndex].state); } }
        function redo() { if (historyIndex < history.length - 1) { historyIndex++; restoreState(history[historyIndex].state); } }
        
        function restoreState(savedState) { 
            state = JSON.parse(JSON.stringify(savedState)); 
            document.getElementById('inp-brightness').value = state.brightness; 
            document.getElementById('inp-contrast').value = state.contrast; 
            document.getElementById('inp-saturation').value = state.saturation; 
            document.getElementById('wm-text').value = state.wmText; 
            document.getElementById('wm-color').value = state.wmColor; 
            document.getElementById('wm-opacity').value = state.wmOpacity; 
            document.getElementById('wm-size').value = state.wmSize; 
            
            document.querySelectorAll('.wm-pos-btn').forEach(b => b.classList.remove('active')); 
            const activeBtn = document.querySelector(`.wm-pos-btn[data-pos="${state.wmPosition}"]`);
            if(activeBtn) activeBtn.classList.add('active');
            
            updatePreview(); 
            updateWatermarkPreview(); 
            updateHistoryButtons(); 
        }
        
        function updateHistoryButtons() { 
            document.getElementById('btn-undo').disabled = historyIndex <= 0; 
            document.getElementById('btn-redo').disabled = historyIndex >= history.length - 1; 
        }

        // --- GALLERY LOGIC ---
        function initGallery() { 
            const grid = document.getElementById('gallery-grid'); 
            
            grid.querySelectorAll('.btn-edit').forEach(btn => { 
                btn.onclick = (e) => { 
                    e.stopPropagation(); 
                    openEditor(btn.closest('.card').dataset.id, btn.closest('.card').querySelector('img').src); 
                }; 
            }); 
            
            grid.querySelectorAll('.btn-download').forEach(btn => { 
                btn.onclick = (e) => { 
                    e.stopPropagation(); 
                    window.location.href = '?action=download&id=' + btn.closest('.card').dataset.id; 
                }; 
            }); 
            
            grid.querySelectorAll('.btn-del-single').forEach(btn => { 
                btn.onclick = (e) => { 
                    e.stopPropagation(); 
                    if(confirm('Delete this image?')) deleteImages([btn.closest('.card').dataset.id]); 
                }; 
            }); 
            
            grid.querySelectorAll('.card').forEach(card => { 
                card.onclick = (e) => { 
                    if(e.target.closest('button')) return; 
                    card.classList.toggle('selected'); 
                    updateSelectionUI(); 
                }; 
            }); 
        }
        
        function updateSelectionUI() { 
            const selected = document.querySelectorAll('.card.selected'); 
            const btn = document.getElementById('btn-delete-all'); 
            btn.style.display = selected.length > 0 ? 'block' : 'none'; 
            btn.onclick = () => { if(confirm('Delete selected?')) deleteImages(Array.from(selected).map(c => c.dataset.id)); }; 
        }
        
        function deleteImages(ids) { 
            const fd = new FormData(); 
            fd.append('action', 'delete'); 
            fd.append('ids', JSON.stringify(ids)); 
            fetch('', { method: 'POST', body: fd }).then(r => r.json()).then(d => { 
                if(d.success) { 
                    ids.forEach(id => { 
                        const el = document.querySelector(`.card[data-id="${id}"]`); 
                        if(el) el.remove(); 
                        const th = document.querySelector(`.thumb-item[data-id="${id}"]`); 
                        if(th) th.remove(); 
                    }); 
                    showToast('Deleted'); 
                } 
            }); 
        }
        
        function addImageToGallery(img) { 
            const grid = document.getElementById('gallery-grid'); 
            const placeholder = document.getElementById('placeholder-empty'); 
            if(placeholder) placeholder.remove(); 
            const card = document.createElement('div'); 
            card.className = 'card'; 
            card.dataset.id = img.id; 
            card.innerHTML = `<img src="${img.filename}?t=${new Date().getTime()}" loading="lazy"><div class="card-overlay"><button class="btn btn-success btn-sm btn-download">↓</button><button class="btn btn-primary btn-sm btn-edit">Edit</button><button class="btn btn-danger btn-sm btn-del-single">🗑️</button></div>`; 
            grid.prepend(card); 
            initGallery(); 
            loadSidebar(); 
        }

        // --- UPLOAD LOGIC ---
        function initUploader() { 
            const input = document.getElementById('file-input'); 
            input.addEventListener('change', () => { 
                if(input.files.length) uploadFiles(input.files); 
                input.value = ''; 
            }); 
        }
        
        function uploadFiles(files) { 
            showToast('Uploading...'); 
            const fd = new FormData(); 
            fd.append('action', 'upload'); 
            for(let f of files) fd.append('files[]', f); 
            fetch('', { method: 'POST', body: fd }).then(r => r.json()).then(d => { 
                if(d.success) { 
                    d.images.forEach(img => addImageToGallery(img)); 
                    showToast('Uploaded!'); 
                } 
            }); 
        }

        // --- EDITOR LOGIC ---
        function switchView(view) { 
            document.querySelectorAll('.view-section').forEach(s => s.classList.remove('active')); 
            document.getElementById(view + '-view').classList.add('active'); 
            const histControls = document.getElementById('history-controls'); 
            if(view === 'library') { 
                currentEditId = null; 
                histControls.style.display = 'none'; 
                clearHistory(); 
            } else { 
                histControls.style.display = 'flex'; 
            } 
        }
        
        function clearHistory() { history = []; historyIndex = -1; }
        
        function openEditor(id, src) { 
            currentEditId = id; 
            clearHistory(); 
            state = { brightness: 100, contrast: 100, saturation: 100, rotate: 0, flipH: false, flipV: false, crop: null, wmText: '', wmColor: '#ffffff', wmOpacity: 70, wmSize: 3, wmPosition: 'mc' }; 
            
            const img = document.getElementById('stage-img'); 
            img.src = src.split('?')[0] + '?t=' + new Date().getTime(); 
            img.onload = () => { 
                document.getElementById('edit-width').value = img.naturalWidth; 
                document.getElementById('edit-height').value = img.naturalHeight; 
                originalAspectRatio = img.naturalWidth / img.naturalHeight; 
                saveState('Initial'); 
                updatePreview(); 
                updateWatermarkPreview(); 
            }; 
            
            // Reset UI controls
            document.getElementById('inp-brightness').value = 100; 
            document.getElementById('inp-contrast').value = 100; 
            document.getElementById('inp-saturation').value = 100; 
            document.getElementById('wm-text').value = ''; 
            document.querySelectorAll('.wm-pos-btn').forEach(b => b.classList.remove('active')); 
            const posBtn = document.querySelector(`.wm-pos-btn[data-pos="mc"]`);
            if(posBtn) posBtn.classList.add('active');
            
            switchView('editor'); 
            loadSidebar(); 
        }
        
        function loadSidebar() { 
            const list = document.getElementById('sidebar-list'); 
            list.innerHTML = ''; 
            document.querySelectorAll('.card').forEach(card => { 
                const id = card.dataset.id; 
                const src = card.querySelector('img').src; 
                const div = document.createElement('div'); 
                div.className = 'thumb-item' + (id === currentEditId ? ' active' : ''); 
                div.dataset.id = id; 
                div.onclick = () => openEditor(id, src); 
                div.innerHTML = `<img src="${src}">`; 
                list.appendChild(div); 
            }); 
        }

        // --- TRANSFORMS & FILTERS ---
        function applyTransform(type, val) { 
            saveState('Transform'); 
            if(type === 'rotate') state.rotate = (state.rotate + val) % 360; 
            if(type === 'flip') { 
                if(val === 'h') state.flipH = !state.flipH; 
                else state.flipV = !state.flipV; 
            } 
            updatePreview(); 
        }
        
        function updateFilter(type, val) { state[type] = val; updatePreview(); }
        
        document.querySelectorAll('input[type="range"]').forEach(slider => { 
            slider.addEventListener('change', () => { saveState('Filter'); }); 
        });
        
        function updatePreview() { 
            const img = document.getElementById('stage-img'); 
            const wrap = document.getElementById('img-wrapper'); 
            document.getElementById('val-brightness').innerText = state.brightness + '%'; 
            document.getElementById('val-contrast').innerText = state.contrast + '%'; 
            document.getElementById('val-saturation').innerText = state.saturation + '%'; 
            img.style.filter = `brightness(${state.brightness}%) contrast(${state.contrast}%) saturate(${state.saturation}%)`; 
            let sx = state.flipH ? -1 : 1; 
            let sy = state.flipV ? -1 : 1; 
            wrap.style.transform = `rotate(${state.rotate}deg) scale(${sx}, ${sy})`; 
        }

        // --- WATERMARK ---
        function setWmPosition(pos) { 
            state.wmPosition = pos; 
            document.querySelectorAll('.wm-pos-btn').forEach(b => b.classList.remove('active')); 
            document.querySelector(`.wm-pos-btn[data-pos="${pos}"]`).classList.add('active'); 
            updateWatermarkPreview(); 
        }
        
        function updateWatermarkPreview() { 
            const canvas = document.getElementById('wm-canvas'); 
            const ctx = canvas.getContext('2d'); 
            const img = document.getElementById('stage-img'); 
            canvas.width = img.clientWidth; 
            canvas.height = img.clientHeight; 
            ctx.clearRect(0, 0, canvas.width, canvas.height); 
            
            state.wmText = document.getElementById('wm-text').value; 
            state.wmColor = document.getElementById('wm-color').value; 
            state.wmOpacity = document.getElementById('wm-opacity').value; 
            state.wmSize = parseInt(document.getElementById('wm-size').value); 
            
            if (!state.wmText) return; 
            
            let hex = state.wmColor.replace('#', ''); 
            let r = parseInt(hex.substring(0, 2), 16); 
            let g = parseInt(hex.substring(2, 4), 16); 
            let b = parseInt(hex.substring(4, 6), 16); 
            let a = state.wmOpacity / 100; 
            ctx.fillStyle = `rgba(${r},${g},${b},${a})`; 
            
            const sizes = { 2: 14, 3: 20, 5: 30 }; 
            const fontSize = sizes[state.wmSize] || 20; 
            ctx.font = `bold ${fontSize}px Arial`; 
            
            const textWidth = ctx.measureText(state.wmText).width; 
            const padding = 20; 
            let x = 0, y = 0; 
            
            switch(state.wmPosition) { 
                case 'tl': x = padding; y = padding + fontSize; break; 
                case 'tc': x = (canvas.width/2) - (textWidth/2); y = padding + fontSize; break; 
                case 'tr': x = canvas.width - textWidth - padding; y = padding + fontSize; break; 
                case 'ml': x = padding; y = (canvas.height/2) + (fontSize/2); break; 
                case 'mc': x = (canvas.width/2) - (textWidth/2); y = (canvas.height/2) + (fontSize/2); break; 
                case 'mr': x = canvas.width - textWidth - padding; y = (canvas.height/2) + (fontSize/2); break; 
                case 'bl': x = padding; y = canvas.height - padding; break; 
                case 'bc': x = (canvas.width/2) - (textWidth/2); y = canvas.height - padding; break; 
                case 'br': x = canvas.width - textWidth - padding; y = canvas.height - padding; break; 
            } 
            ctx.fillText(state.wmText, x, y); 
        }
        
        function toggleAspectLock() { 
            aspectRatioLocked = !aspectRatioLocked; 
            document.getElementById('lock-aspect').innerText = aspectRatioLocked ? '🔒' : '🔓'; 
        }
        
        function handleResizeInput(type) { 
            if(!aspectRatioLocked) return; 
            const w = document.getElementById('edit-width'); 
            const h = document.getElementById('edit-height'); 
            if(type === 'w') h.value = Math.round(w.value / originalAspectRatio); 
            else w.value = Math.round(h.value * originalAspectRatio); 
        }

        // --- CROPPING LOGIC ---
        function toggleCropMode() { 
            cropModeActive = !cropModeActive; 
            const box = document.getElementById('crop-box'); 
            const ctrl = document.getElementById('crop-controls'); 
            const btn = document.getElementById('btn-crop-toggle'); 
            
            if(cropModeActive) { 
                btn.innerText = "Cancel"; 
                ctrl.style.display = 'block'; 
                const img = document.getElementById('stage-img'); 
                box.style.width = (img.clientWidth/2) + 'px'; 
                box.style.height = (img.clientHeight/2) + 'px'; 
                box.style.left = (img.offsetLeft + img.clientWidth/4) + 'px'; 
                box.style.top = (img.offsetTop + img.clientHeight/4) + 'px'; 
                box.classList.add('active'); 
                makeDraggable(box); 
                makeResizable(box); 
            } else { 
                btn.innerText = "Start Cropping"; 
                ctrl.style.display = 'none'; 
                box.classList.remove('active'); 
            } 
        }
        
        function applyCrop() { 
            const box = document.getElementById('crop-box'); 
            const img = document.getElementById('stage-img'); 
            const imgRect = img.getBoundingClientRect(); 
            const boxRect = box.getBoundingClientRect(); 
            
            const scaleX = img.naturalWidth / img.clientWidth; 
            const scaleY = img.naturalHeight / img.clientHeight; 
            
            let x = (boxRect.left - imgRect.left) * scaleX; 
            let y = (boxRect.top - imgRect.top) * scaleY; 
            let w = boxRect.width * scaleX; 
            let h = boxRect.height * scaleY; 
            
            x = Math.max(0, x); 
            y = Math.max(0, y); 
            w = Math.min(w, img.naturalWidth - x); 
            h = Math.min(h, img.naturalHeight - y); 
            
            state.crop = { x: Math.round(x), y: Math.round(y), w: Math.round(w), h: Math.round(h) }; 
            
            document.getElementById('edit-width').value = Math.round(w); 
            document.getElementById('edit-height').value = Math.round(h); 
            saveState('Crop'); 
            showToast('Crop Area Set'); 
            toggleCropMode(); 
        }
        
        function makeDraggable(el) { 
            let pos1=0, pos2=0, pos3=0, pos4=0; 
            el.onmousedown = dragMouseDown; 
            
            function dragMouseDown(e) { 
                if(e.target.classList.contains('crop-handle')) return; 
                e.preventDefault(); 
                pos3 = e.clientX; 
                pos4 = e.clientY; 
                document.onmouseup = closeDragElement; 
                document.onmousemove = elementDrag; 
            } 
            
            function elementDrag(e) { 
                e.preventDefault(); 
                pos1 = pos3 - e.clientX; 
                pos2 = pos4 - e.clientY; 
                pos3 = e.clientX; 
                pos4 = e.clientY; 
                el.style.top = (el.offsetTop - pos2) + "px"; 
                el.style.left = (el.offsetLeft - pos1) + "px"; 
            } 
            
            function closeDragElement() { 
                document.onmouseup = null; 
                document.onmousemove = null; 
            } 
        }
        
        function makeResizable(el) { 
            const handles = el.querySelectorAll('.crop-handle'); 
            handles.forEach(h => { 
                h.onmousedown = function(e) { 
                    e.stopPropagation(); 
                    e.preventDefault(); 
                    let startW = el.clientWidth, startH = el.clientHeight, startX = e.clientX, startY = e.clientY; 
                    document.onmousemove = function(e) { 
                        let dx = e.clientX - startX, dy = e.clientY - startY; 
                        if(h.classList.contains('handle-se')) { 
                            el.style.width = (startW + dx) + 'px'; 
                            el.style.height = (startH + dy) + 'px'; 
                        } 
                    }; 
                    document.onmouseup = function() { 
                        document.onmouseup = null; 
                        document.onmousemove = null; 
                    }; 
                }; 
            }); 
        }

        // --- SAVE ---
        function saveImage(mode) {
            if(!currentEditId) return; 
            showToast('Processing...');
            
            const fd = new FormData();
            fd.append('action', 'process'); 
            fd.append('src', currentEditId); 
            fd.append('saveMode', mode);
            fd.append('width', document.getElementById('edit-width').value); 
            fd.append('height', document.getElementById('edit-height').value);
            fd.append('brightness', state.brightness); 
            fd.append('contrast', state.contrast); 
            fd.append('saturation', state.saturation);
            fd.append('rotate', state.rotate); 
            fd.append('flipH', state.flipH ? 'true' : 'false'); 
            fd.append('flipV', state.flipV ? 'true' : 'false');
            fd.append('wm_text', state.wmText); 
            fd.append('wm_color', state.wmColor); 
            fd.append('wm_size', state.wmSize);
            fd.append('wm_opacity', state.wmOpacity); 
            fd.append('wm_position', state.wmPosition);
            if(state.crop) fd.append('crop', JSON.stringify(state.crop));

            fetch('', { method: 'POST', body: fd }).then(r => r.json()).then(d => {
                if(d.success) {
                    showToast('Saved!');
                    if(mode === 'overwrite') {
                        // Refresh current editor view
                        const stageImg = document.getElementById('stage-img');
                        stageImg.src = d.newSrc + '?t=' + new Date().getTime();
                        
                        // Refresh Gallery Card
                        const cardImg = document.querySelector(`.card[data-id="${currentEditId}"] img`);
                        if(cardImg) cardImg.src = d.newSrc + '?t=' + new Date().getTime();
                        
                        // Refresh Sidebar
                        const sideImg = document.querySelector(`.thumb-item[data-id="${currentEditId}"] img`);
                        if(sideImg) sideImg.src = d.newSrc + '?t=' + new Date().getTime();

                        // Reset state for next edit
                        state.crop = null; state.rotate = 0; state.flipH = false; state.flipV = false; 
                        state.brightness = 100; state.contrast = 100; state.saturation = 100; state.wmText = '';
                        
                        document.getElementById('edit-width').value = d.newWidth; 
                        document.getElementById('edit-height').value = d.newHeight; 
                        originalAspectRatio = d.newWidth / d.newHeight;
                        
                        clearHistory(); 
                        saveState('Initial'); 
                        updatePreview(); 
                        updateWatermarkPreview();
                    } else {
                        // Save Copy -> Add new image to gallery and switch view
                        addImageToGallery({ id: d.savedId, filename: d.newSrc });
                        switchView('library');
                    }
                } else showToast('Error: ' + (d.error || 'Unknown'), true);
            }).catch(e => showToast('Connection Error', true));
        }

        // --- UTILS ---
        function initDragDrop() { 
            const dz = document.getElementById('global-drop-zone'); 
            window.addEventListener('dragenter', e => { e.preventDefault(); dz.classList.add('active'); }); 
            dz.addEventListener('dragover', e => e.preventDefault()); 
            dz.addEventListener('dragleave', e => { if(e.target === dz) dz.classList.remove('active'); }); 
            dz.addEventListener('drop', e => { e.preventDefault(); dz.classList.remove('active'); uploadFiles(e.dataTransfer.files); }); 
        }
        
        function showToast(msg, err=false) { 
            const t = document.getElementById('toast'); 
            t.innerText = msg; 
            t.className = err ? 'error show' : 'show'; 
            setTimeout(() => t.classList.remove('show'), 3000); 
        }
    </script>
</body>
</html>