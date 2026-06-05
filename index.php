<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>MShare - Network File Sharing</title>
    <meta name="description" content="A premium network file sharing application.">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

    <div class="container">
        <header class="glass-panel">
            <div class="logo">
                <i class="fa-solid fa-house-signal"></i> MShare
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
                    <!-- Room cards will be rendered here -->
                </div>
            </div>

            <!-- Room View -->
            <div id="room-view" class="room-view">
                <div class="room-header">
                    <div>
                        <button class="btn btn-secondary" onclick="app.leaveRoom()" style="margin-bottom: 1rem; padding: 0.5rem 1rem; font-size: 0.9rem;">
                            <i class="fa-solid fa-arrow-left"></i> Leave Room
                        </button>
                        <button class="btn btn-secondary" onclick="app.cleanRoom()" style="margin-bottom: 1rem; margin-left: 0.5rem; padding: 0.5rem 1rem; font-size: 0.9rem; color: #ef4444; border-color: rgba(239, 68, 68, 0.3);">
                            <i class="fa-solid fa-broom"></i> Clean Room
                        </button>
                        <h2 id="current-room-name">Room Name</h2>
                    </div>
                </div>

                <div class="room-content">
                    <div class="files-section glass-panel" style="padding: 2rem;">
                        <h3>Shared Files</h3>
                        
                        <div class="upload-zone" id="upload-zone" onclick="document.getElementById('file-input').click()">
                            <i class="fa-solid fa-cloud-arrow-up"></i>
                            <h4>Click or drag files here to share</h4>
                            <p>Files will automatically download for all devices in this room.</p>
                            <input type="file" id="file-input" style="display: none;" onchange="app.handleFileUpload(event)">
                        </div>

                        <div class="files-list" id="files-list">
                            <!-- File items will be rendered here -->
                        </div>
                    </div>

                    <div class="devices-section glass-panel" style="padding: 2rem; align-self: start;">
                        <h3 style="margin-bottom: 1rem;">Devices in Room</h3>
                        <div class="devices-list" id="devices-list">
                            <!-- Device items will be rendered here -->
                        </div>
                        
                        <h3 style="margin-top: 2rem; margin-bottom: 1rem; font-size: 1.1rem; color: var(--text-secondary);">Device History</h3>
                        <div class="devices-list" id="device-log-list">
                            <!-- Device log items will be rendered here -->
                        </div>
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
                <button class="btn" onclick="app.createRoom()">Create & Join</button>
            </div>
        </div>
    </div>

    <script src="assets/js/app.js"></script>
</body>
</html>
