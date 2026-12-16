<?php
require_once('/var/www/html/ci_guard.php');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>MShare - Network File Sharing</title>
    <meta name="description" content="A premium network file sharing application.">
    <!-- Pure Offline Zero-CDN Vector Icons -->
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/assets/css/style.css') ?>">
</head>
<body>

    <div class="container">
        <header class="glass-panel">
            <div class="logo">
                <i class="fa-solid fa-house-signal"></i> MShare
            </div>
            <div style="margin-left: auto; margin-right: 16px; display: flex; align-items: center; gap: 12px;">
                <button type="button" onclick="window.GatewayQrModal && GatewayQrModal.open({ app: 'mshare', title: 'MShare Rooms', accent: '#8b5cf6', desc: 'Scan from MShare Android APK to link instantly to this Gateway on local Wi-Fi.' })" style="display:inline-flex;align-items:center;gap:6px;padding:7px 12px;border-radius:10px;border:1px solid rgba(168,85,247,0.45);background:rgba(168,85,247,0.14);color:#e9d5ff;font-size:0.82rem;font-weight:700;cursor:pointer;" title="1-Scan Pair Phone / Install MShare APK">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><path d="M14 14h3v3h-3zM20 14v3h-3M14 20h6v-3"/></svg>
                    <span>Pair QR</span>
                </button>
                <a href="/" style="color: var(--accent, #a855f7); text-decoration: none; font-size: 1.5rem;" title="Gateway">🌍</a>
            </div>
            <div class="user-info" id="user-info">
                <div class="device-badge">
                    <i class="fa-solid fa-laptop"></i>
                    <span id="device-name-display">Device Name</span>
                </div>
            </div>
        </header>

        <main>
            <!-- House View -->
            <div id="house-view" class="house-view">
                <div class="room-actions">
                    <h2>Active Rooms</h2>
                    <button class="btn" onclick="app.showCreateRoomModal()">
                        <i class="fa-solid fa-plus"></i> Create Room
                    </button>
                </div>
                <div class="rooms-grid" id="rooms-grid">
                    <!-- Room cards rendered here -->
                </div>

                <!-- Recycle Bin — always visible below rooms grid -->
                <div class="recycle-bin-section">
                    <div class="room-card recycle-card glass-panel" id="recycle-bin-card">
                        <div class="recycle-card-inner">
                            <div class="recycle-icon-wrap">
                                <i class="fa-solid fa-trash-can"></i>
                            </div>
                            <div>
                                <h3>Recycle Room</h3>
                                <p id="recycle-count">0 item(s)</p>
                            </div>
                        </div>
                        <div id="recycle-size-badge" class="room-storage-bar tier-clean" style="margin-top: 0.5rem;">
                            <i class="fa-solid fa-database"></i> Empty
                        </div>
                    </div>
                </div>
            </div>

            <!-- Room View -->
            <div id="room-view" class="room-view">
                <div class="room-header">
                    <div class="room-header-left">
                        <button class="btn btn-secondary" onclick="app.leaveRoom()" style="padding: 0.5rem 1rem; font-size: 0.9rem;">
                            <i class="fa-solid fa-arrow-left"></i> Leave Room
                        </button>
                        <button id="btn-clean-room" class="btn btn-secondary" onclick="app.cleanRoom()" style="padding: 0.5rem 1rem; font-size: 0.9rem; color: #f59e0b; border-color: rgba(245,158,11,0.3);">
                            <i class="fa-solid fa-broom"></i> Clean Room
                        </button>
                        <button id="btn-demolish-room" class="btn btn-secondary" onclick="app.demolishRoom()" style="padding: 0.5rem 1rem; font-size: 0.9rem; color: #ef4444; border-color: rgba(239,68,68,0.3);">
                            <i class="fa-solid fa-bomb"></i> Demolish Room
                        </button>
                        <h2 id="current-room-name">Room Name</h2>
                    </div>
                </div>

                <div class="room-content">
                    <div class="files-section glass-panel" style="padding: 2rem;">
                        <h3>Shared Files</h3>

                        <div class="upload-zone-wrap">
                            <div class="upload-zone" id="upload-zone" onclick="document.getElementById('file-input').click()">
                                <i class="fa-solid fa-cloud-arrow-up"></i>
                                <h4>Click or drag files here to share</h4>
                                <p>Select one or multiple files — each uploads in sequence.</p>
                                <input type="file" id="file-input" style="display: none;" multiple onchange="app.handleFileUpload(event)">
                            </div>
                        </div>

                        <div class="files-list" id="files-list">
                            <!-- File items rendered here -->
                        </div>
                    </div>

                    <div class="devices-section glass-panel" style="padding: 2rem; align-self: start;">
                        <h3 style="margin-bottom: 1rem;">Devices in Room</h3>
                        <div class="devices-list" id="devices-list"></div>

                        <h3 style="margin-top: 2rem; margin-bottom: 1rem; font-size: 1.1rem; color: var(--text-secondary);">Device History</h3>
                        <div class="devices-list" id="device-log-list"></div>
                    </div>
                </div>
            </div>
        </main>
    </div>

    <!-- Modals -->
    <div class="modal-overlay" id="name-modal">
        <div class="modal glass-panel">
            <h3>Welcome to MShare</h3>
            <p style="color: var(--text-secondary); margin-bottom: 1.5rem; font-size: 0.9rem;">Enter a name for your device to continue.</p>
            <div class="form-group">
                <input type="text" id="device-name-input" class="form-control" placeholder="e.g. My Laptop">
            </div>
            <div class="modal-actions">
                <button class="btn" onclick="app.setDeviceName()">Continue</button>
            </div>
        </div>
    </div>

    <div class="modal-overlay" id="create-room-modal">
        <div class="modal glass-panel">
            <h3>Create a Room</h3>
            <div class="form-group">
                <label>Room Name</label>
                <input type="text" id="room-name-input" class="form-control" placeholder="e.g. Living Room">
            </div>
            <div class="form-group">
                <label>Max Devices (Min: 2)</label>
                <input type="number" id="room-max-devices" class="form-control" min="2" value="2">
            </div>
            <div class="modal-actions">
                <button class="btn btn-secondary" onclick="app.closeModals()">Cancel</button>
                <button class="btn" onclick="app.createRoom()">Create &amp; Join</button>
            </div>
        </div>
    </div>

    <!-- Room Enter Cinematic Overlay -->
    <div id="room-enter-overlay" class="room-enter-overlay">
        <div class="room-enter-card">
            <div class="room-enter-icon"><i class="fa-solid fa-door-open"></i></div>
            <div class="room-enter-label">ENTERING ROOM</div>
            <div id="room-enter-name" class="room-enter-name">Room Name</div>
            <div class="room-enter-divider"></div>
            <div class="room-enter-storage-row">
                <span class="room-enter-storage-title">STORAGE USED</span>
                <span id="room-enter-size" class="room-enter-size-val tier-clean">Empty</span>
            </div>
            <div class="room-enter-progress-track">
                <div id="room-enter-bar" class="room-enter-progress-fill tier-clean"></div>
            </div>
        </div>
    </div>

    <script src="assets/js/app.js?v=<?= filemtime(__DIR__ . '/assets/js/app.js') ?>"></script>
    <script src="/gateway_qr_modal.js?v=<?= @filemtime('/var/www/html/gateway_qr_modal.js') ?: 1 ?>"></script>
</body>
</html>
