const CHUNK_SIZE = 5 * 1024 * 1024; // 5MB per chunk

const app = {
    deviceId: null,
    deviceName: null,
    currentRoomId: null,
    pollInterval: null,
    downloadedFiles: new Set(),
    state: { rooms: [] },
    activeUploads: {}, // track in-progress uploads

    init() {
        this.deviceId = localStorage.getItem('mshare_device_id');
        this.deviceName = localStorage.getItem('mshare_device_name');
        
        if (!this.deviceId) {
            this.deviceId = 'dev_' + Math.random().toString(36).substr(2, 9) + Date.now();
            localStorage.setItem('mshare_device_id', this.deviceId);
        }

        if (!this.deviceName) {
            document.getElementById('name-modal').classList.add('active');
        } else {
            this.updateDeviceInfo();
            this.startPolling();
        }

        this.setupDragAndDrop();
    },

    updateDeviceInfo() {
        document.getElementById('device-name-display').textContent = this.deviceName;
    },

    setDeviceName() {
        const input = document.getElementById('device-name-input').value.trim();
        if (input) {
            this.deviceName = input;
            localStorage.setItem('mshare_device_name', this.deviceName);
            document.getElementById('name-modal').classList.remove('active');
            this.updateDeviceInfo();
            this.startPolling();
        }
    },

    startPolling() {
        this.pollState();
        if (this.pollInterval) clearInterval(this.pollInterval);
        this.pollInterval = setInterval(() => this.pollState(), 2000);
    },

    async pollState() {
        try {
            const res = await fetch('api/action.php?action=state');
            const data = await res.json();
            if (data.success) {
                this.state = data.state;
                this.render();
            }
        } catch (e) {
            console.error('Failed to poll state:', e);
        }
    },

    render() {
        if (this.currentRoomId) {
            this.renderRoomView();
        } else {
            this.renderHouseView();
        }
    },

    renderHouseView() {
        document.getElementById('house-view').style.display = 'flex';
        document.getElementById('room-view').style.display = 'none';

        const grid       = document.getElementById('rooms-grid');
        const recycleBin = document.getElementById('recycle-bin-card');
        grid.innerHTML   = '';

        const normalRooms = (this.state.rooms || []).filter(r => r.id !== 'recycle_room');
        const recycleRoom = (this.state.rooms || []).find(r => r.id === 'recycle_room');

        if (normalRooms.length === 0) {
            grid.innerHTML = '<p style="color: var(--text-secondary); grid-column: 1/-1;">No active rooms. Create one to start sharing!</p>';
        } else {
            normalRooms.forEach(room => {
                const isFull  = room.devices.length >= room.max_devices;
                const totalSize = room.total_size || 0;
                const { label: sizeLabel, cls: sizeCls } = this._storageTier(totalSize);

                const card = document.createElement('div');
                card.className = 'room-card glass-panel';
                card.innerHTML = `
                    <h3><i class="fa-solid fa-door-open"></i> ${room.name}</h3>
                    <p>${room.files.length} file(s) shared</p>
                    <div class="room-storage-bar ${sizeCls}">
                        <span class="room-storage-icon"><i class="fa-solid fa-database"></i></span>
                        <span class="room-storage-label">${sizeLabel}</span>
                    </div>
                    <div class="room-meta">
                        <span><i class="fa-solid fa-users"></i> ${room.devices.length} / ${room.max_devices}</span>
                        <span style="color: ${isFull ? '#ef4444' : '#10b981'}">${isFull ? 'Full' : 'Available'}</span>
                    </div>
                `;
                if (!isFull) {
                    card.onclick = () => this.enterRoom(room);
                } else {
                    card.style.opacity = '0.7';
                    card.style.cursor  = 'not-allowed';
                }
                grid.appendChild(card);
            });
        }

        // Update recycle bin card
        if (recycleBin && recycleRoom) {
            const { label: rLabel, cls: rCls } = this._storageTier(recycleRoom.total_size || 0);
            document.getElementById('recycle-count').textContent = recycleRoom.files.length + ' item(s)';
            const badge = document.getElementById('recycle-size-badge');
            badge.textContent  = rLabel;
            badge.className    = 'room-storage-bar ' + rCls;
            recycleBin.onclick = () => this.enterRoom(recycleRoom);
        }
    },

    renderRoomView() {
        document.getElementById('house-view').style.display = 'none';
        document.getElementById('room-view').style.display = 'block';

        const room = this.state.rooms.find(r => r.id === this.currentRoomId);
        if (!room) {
            this.currentRoomId = null;
            this.render();
            return;
        }

        const isRecycle = room.id === 'recycle_room';
        document.getElementById('current-room-name').textContent = room.name;

        // Toggle upload zone visibility & header buttons
        const uploadZone   = document.getElementById('upload-zone');
        const cleanBtn     = document.getElementById('btn-clean-room');
        const demolishBtn  = document.getElementById('btn-demolish-room');
        if (uploadZone)  uploadZone.closest('.files-section').querySelector('.upload-zone-wrap').style.display = isRecycle ? 'none' : 'block';
        if (cleanBtn)    cleanBtn.style.display    = isRecycle ? 'none' : '';
        if (demolishBtn) demolishBtn.style.display = isRecycle ? 'none' : '';

        // Render Devices
        const devicesList = document.getElementById('devices-list');
        devicesList.innerHTML = '';
        room.devices.forEach(dev => {
            const el = document.createElement('div');
            el.className = 'device-item';
            const isMe = dev.id === this.deviceId;
            el.innerHTML = `
                <div class="status"></div>
                <div><div style="font-weight: 500;">${dev.name} ${isMe ? '(You)' : ''}</div></div>
            `;
            devicesList.appendChild(el);
        });

        // Render Device Log
        const logList = document.getElementById('device-log-list');
        if (logList) {
            logList.innerHTML = '';
            if (room.device_log && room.device_log.length > 0) {
                room.device_log.forEach(dev => {
                    const el = document.createElement('div');
                    el.className = 'device-item';
                    el.style.opacity = '0.7';
                    const date = new Date(dev.first_joined_at * 1000).toLocaleTimeString([], {hour: '2-digit', minute:'2-digit'});
                    el.innerHTML = `
                        <div class="status" style="background: var(--text-secondary); box-shadow: none;"></div>
                        <div style="flex-grow: 1;">
                            <div style="font-size: 0.9rem;">${dev.name}</div>
                            <div style="font-size: 0.75rem; color: var(--text-secondary);">Joined: ${date}</div>
                        </div>
                    `;
                    logList.appendChild(el);
                });
            } else {
                logList.innerHTML = '<p style="color: var(--text-secondary); font-size: 0.85rem;">No history available.</p>';
            }
        }

        // Render Files
        const filesList = document.getElementById('files-list');
        filesList.innerHTML = '';
        if (room.files.length === 0) {
            const emptyMsg = isRecycle ? 'Recycle Room is empty.' : 'No files shared yet.';
            filesList.innerHTML = `<p style="color: var(--text-secondary); text-align: center; padding: 2rem 0;">${emptyMsg}</p>`;
        } else {
            const sortedFiles = [...room.files].sort((a,b) => (b.deleted_at || b.timestamp) - (a.deleted_at || a.timestamp));

            sortedFiles.forEach(file => {
                const el = document.createElement('div');
                el.className = 'file-item';

                let sizeStr = file.size + ' B';
                if (file.size > 1024*1024*1024) sizeStr = (file.size / (1024*1024*1024)).toFixed(2) + ' GB';
                else if (file.size > 1024*1024) sizeStr = (file.size / (1024*1024)).toFixed(2) + ' MB';
                else if (file.size > 1024) sizeStr = (file.size / 1024).toFixed(2) + ' KB';

                const originNote = isRecycle && file.deleted_from
                    ? ` <span style="color:var(--text-secondary);font-size:0.75rem;">from <em>${file.deleted_from}</em></span>`
                    : '';

                const actionBtns = isRecycle
                    ? `<div style="display:flex;gap:6px;">
                           <button class="btn btn-secondary" onclick="app.downloadFile('${file.id}')" title="Download"><i class="fa-solid fa-download"></i></button>
                           <button class="btn-icon btn-icon-danger" onclick="app.purgeFile('${file.id}')" title="Delete permanently"><i class="fa-solid fa-skull"></i></button>
                       </div>`
                    : `<div style="display:flex;gap:6px;">
                           <button class="btn btn-secondary" onclick="app.downloadFile('${file.id}')" title="Download"><i class="fa-solid fa-download"></i></button>
                           <button class="btn-icon btn-icon-trash" onclick="app.deleteFile('${file.id}')" title="Delete (to Recycle)"><i class="fa-solid fa-trash"></i></button>
                       </div>`;

                el.innerHTML = `
                    <div class="file-info">
                        <i class="fa-solid fa-file file-icon ${isRecycle ? 'recycle-file-icon' : ''}"></i>
                        <div class="file-details">
                            <h4>${file.name}${originNote}</h4>
                            <p>${sizeStr} • from ${file.sender_name}</p>
                        </div>
                    </div>
                    ${actionBtns}
                `;
                filesList.appendChild(el);
            });
        }
    },

    showCreateRoomModal() {
        document.getElementById('create-room-modal').classList.add('active');
    },

    closeModals() {
        document.querySelectorAll('.modal-overlay').forEach(el => el.classList.remove('active'));
    },

    async createRoom() {
        const name = document.getElementById('room-name-input').value.trim() || 'New Room';
        const maxDevices = parseInt(document.getElementById('room-max-devices').value) || 2;

        try {
            const res = await fetch('api/action.php?action=create_room', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({ name, max_devices: maxDevices })
            });
            const data = await res.json();
            if (data.success) {
                this.closeModals();
                this.joinRoom(data.room.id);
            }
        } catch(e) { console.error(e); }
    },

    // Cinematic enter-room transition
    enterRoom(room) {
        const overlay = document.getElementById('room-enter-overlay');
        const nameEl  = document.getElementById('room-enter-name');
        const sizeEl  = document.getElementById('room-enter-size');
        const barEl   = document.getElementById('room-enter-bar');

        const totalSize = room.total_size || 0;
        const { label: sizeLabel, cls: sizeCls, pct } = this._storageTier(totalSize);

        nameEl.textContent  = room.name;
        sizeEl.textContent  = sizeLabel;
        sizeEl.className    = 'room-enter-size-val ' + sizeCls;
        barEl.className     = 'room-enter-progress-fill ' + sizeCls;

        overlay.classList.add('active');

        // Animate the bar after a tick
        requestAnimationFrame(() => {
            setTimeout(() => { barEl.style.width = pct + '%'; }, 80);
        });

        setTimeout(() => {
            overlay.classList.remove('active');
            barEl.style.width = '0%';
            this.joinRoom(room.id);
        }, 1800);
    },

    async joinRoom(roomId) {
        try {
            const res = await fetch('api/action.php?action=join_room', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({ 
                    room_id: roomId, 
                    device_id: this.deviceId, 
                    device_name: this.deviceName 
                })
            });
            const data = await res.json();
            if (data.success) {
                this.currentRoomId = roomId;
                await this.pollState();
                const room = this.state.rooms.find(r => r.id === roomId);
                if (room) {
                    room.files.forEach(f => this.downloadedFiles.add(f.id));
                }
                this.render();
            } else {
                alert('Could not join room: ' + data.error);
            }
        } catch(e) { console.error(e); }
    },

    async leaveRoom() {
        if (!this.currentRoomId) return;
        try {
            await fetch('api/action.php?action=leave_room', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({ 
                    room_id: this.currentRoomId, 
                    device_id: this.deviceId 
                })
            });
            this.currentRoomId = null;
            this.render();
        } catch(e) { console.error(e); }
    },

    async cleanRoom() {
        if (!this.currentRoomId) return;
        if (!confirm('Move all files in this room to the Recycle Room?')) return;
        try {
            const res  = await fetch('api/action.php?action=clean_room', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({ room_id: this.currentRoomId })
            });
            const data = await res.json();
            if (data.success) { this.pollState(); }
            else { alert('Failed to clean room: ' + data.error); }
        } catch(e) { console.error(e); }
    },

    async deleteFile(fileId) {
        if (!this.currentRoomId) return;
        try {
            const res  = await fetch('api/action.php?action=delete_file', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({ room_id: this.currentRoomId, file_id: fileId })
            });
            const data = await res.json();
            if (data.success) { this.pollState(); }
            else { alert('Failed to delete file: ' + data.error); }
        } catch(e) { console.error(e); }
    },

    async purgeFile(fileId) {
        if (!confirm('Permanently delete this file? This cannot be undone.')) return;
        try {
            const res  = await fetch('api/action.php?action=purge_file', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({ file_id: fileId })
            });
            const data = await res.json();
            if (data.success) { this.pollState(); }
            else { alert('Failed to purge file: ' + data.error); }
        } catch(e) { console.error(e); }
    },

    async demolishRoom() {
        if (!this.currentRoomId) return;
        const room = this.state.rooms.find(r => r.id === this.currentRoomId);
        if (!room) return;
        if (!confirm(`DEMOLISH "${room.name}"?\n\nAll files will be moved to the Recycle Room. The room will be gone forever.`)) return;
        try {
            const res  = await fetch('api/action.php?action=demolish_room', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({ room_id: this.currentRoomId })
            });
            const data = await res.json();
            if (data.success) {
                this.currentRoomId = null;
                await this.pollState();
                this.render();
            } else { alert('Failed to demolish room: ' + data.error); }
        } catch(e) { console.error(e); }
    },

    downloadFile(fileId) {
        // For recycle room, files are still downloadable via their original upload location
        const roomId = this.currentRoomId;
        const url = `api/download.php?room_id=${roomId}&file_id=${fileId}`;
        const a = document.createElement('a');
        a.href = url;
        a.download = '';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
    },

    async handleFileUpload(e) {
        const files = Array.from(e.target.files);
        if (files.length === 0) return;
        for (const file of files) {
            await this.uploadFile(file);
        }
    },

    setupDragAndDrop() {
        const zone = document.getElementById('upload-zone');
        if (!zone) return;

        ['dragenter', 'dragover', 'dragleave', 'drop'].forEach(eventName => {
            zone.addEventListener(eventName, e => { e.preventDefault(); e.stopPropagation(); }, false);
        });

        ['dragenter', 'dragover'].forEach(eventName => {
            zone.addEventListener(eventName, () => zone.classList.add('dragover'), false);
        });

        ['dragleave', 'drop'].forEach(eventName => {
            zone.addEventListener(eventName, () => zone.classList.remove('dragover'), false);
        });

        zone.addEventListener('drop', async (e) => {
            const files = Array.from(e.dataTransfer.files);
            for (const file of files) {
                await this.uploadFile(file);
            }
        }, false);
    },

    // ---- Storage helpers ----
    _storageTier(bytes) {
        const GB = 1024*1024*1024;
        const MB = 1024*1024;
        const KB = 1024;
        let label, cls, pct;

        if (bytes >= 5 * GB) {
            label = (bytes / GB).toFixed(2) + ' GB';
            cls   = 'tier-extreme';
            pct   = 100;
        } else if (bytes >= 2 * GB) {
            label = (bytes / GB).toFixed(2) + ' GB';
            cls   = 'tier-critical';
            pct   = Math.min(99, 80 + (bytes - 2*GB) / (3*GB) * 19);
        } else if (bytes >= 500 * MB) {
            label = (bytes / GB).toFixed(2) + ' GB';
            cls   = 'tier-high';
            pct   = Math.min(79, 55 + (bytes - 500*MB) / (1.5*GB) * 24);
        } else if (bytes >= 100 * MB) {
            label = (bytes / MB).toFixed(0) + ' MB';
            cls   = 'tier-medium';
            pct   = Math.min(54, 30 + (bytes - 100*MB) / (400*MB) * 24);
        } else if (bytes >= 1 * MB) {
            label = (bytes / MB).toFixed(1) + ' MB';
            cls   = 'tier-low';
            pct   = Math.min(29, 5 + (bytes - MB) / (99*MB) * 24);
        } else if (bytes >= KB) {
            label = (bytes / KB).toFixed(0) + ' KB';
            cls   = 'tier-clean';
            pct   = Math.max(2, (bytes / MB) * 5);
        } else {
            label = bytes > 0 ? bytes + ' B' : 'Empty';
            cls   = 'tier-clean';
            pct   = bytes > 0 ? 1 : 0;
        }

        return { label, cls, pct };
    },

    // ---- Chunked Upload ----
    async uploadFile(file) {
        if (!this.currentRoomId) return;

        const fileId = 'file_' + Math.random().toString(36).substr(2, 9) + Date.now();
        const totalChunks = Math.ceil(file.size / CHUNK_SIZE);

        // Build progress UI inside the upload zone
        const zone = document.getElementById('upload-zone');
        zone.style.pointerEvents = 'none';
        zone.innerHTML = this._buildUploadProgressHTML(file.name, file.size);

        const setProgress = (pct, label) => {
            const bar = document.getElementById('upload-progress-bar');
            const txt = document.getElementById('upload-progress-text');
            const sub = document.getElementById('upload-progress-sub');
            if (bar) bar.style.width = pct + '%';
            if (txt) txt.textContent = Math.round(pct) + '%';
            if (sub && label) sub.textContent = label;
        };

        const startTime = Date.now();

        try {
            for (let i = 0; i < totalChunks; i++) {
                const start = i * CHUNK_SIZE;
                const end   = Math.min(start + CHUNK_SIZE, file.size);
                const chunk = file.slice(start, end);

                const formData = new FormData();
                formData.append('chunk', chunk, 'chunk');
                formData.append('file_id', fileId);
                formData.append('chunk_index', i);
                formData.append('total_chunks', totalChunks);
                formData.append('original_name', file.name);
                formData.append('total_size', file.size);
                formData.append('room_id', this.currentRoomId);
                formData.append('device_id', this.deviceId);
                formData.append('device_name', this.deviceName);

                const pct = ((i + 1) / totalChunks) * 100;
                const elapsed = (Date.now() - startTime) / 1000;
                const speed = elapsed > 0 ? ((i + 1) * CHUNK_SIZE) / elapsed : 0;
                const remaining = totalChunks - i - 1;
                const eta = speed > 0 ? (remaining * CHUNK_SIZE / speed) : 0;

                const label = `Chunk ${i + 1} / ${totalChunks}` +
                    (speed > 0 ? ` • ${this._formatSpeed(speed)}` : '') +
                    (eta > 1  ? ` • ETA ${this._formatTime(eta)}` : '');

                setProgress(pct, label);

                const res  = await fetch('api/upload_chunk.php', { method: 'POST', body: formData });
                const data = await res.json();

                if (!data.success) {
                    throw new Error(data.error || 'Chunk upload failed');
                }

                if (data.done) {
                    // Final chunk registered
                    this.downloadedFiles.add(fileId);
                    setProgress(100, 'Complete!');
                    await new Promise(r => setTimeout(r, 600));
                    this.pollState();
                }
            }
        } catch(e) {
            console.error(e);
            alert('Upload failed: ' + e.message);
        } finally {
            zone.innerHTML = this._defaultUploadZoneHTML();
            zone.style.pointerEvents = 'auto';
            const fi = document.getElementById('file-input');
            if (fi) fi.value = '';
            // Re-bind onclick since we replaced innerHTML
            zone.onclick = () => document.getElementById('file-input').click();
        }
    },

    _buildUploadProgressHTML(filename, size) {
        let sizeStr = size + ' B';
        if (size > 1024*1024*1024) sizeStr = (size / (1024*1024*1024)).toFixed(2) + ' GB';
        else if (size > 1024*1024) sizeStr = (size / (1024*1024)).toFixed(2) + ' MB';
        else if (size > 1024) sizeStr = (size / 1024).toFixed(2) + ' KB';

        return `
            <i class="fa-solid fa-cloud-arrow-up" style="color: var(--accent); font-size: 2.5rem; margin-bottom: 0.75rem;"></i>
            <h4 style="margin-bottom: 0.25rem; word-break: break-all;">${filename}</h4>
            <p style="color: var(--text-secondary); font-size: 0.85rem; margin-bottom: 1.25rem;">${sizeStr}</p>
            <div class="upload-progress-track">
                <div class="upload-progress-fill" id="upload-progress-bar"></div>
            </div>
            <div style="display:flex; justify-content:space-between; margin-top:0.5rem; font-size:0.82rem; color: var(--text-secondary);">
                <span id="upload-progress-sub">Starting...</span>
                <span id="upload-progress-text" style="font-weight:600; color: var(--accent);">0%</span>
            </div>
        `;
    },

    _defaultUploadZoneHTML() {
        return `
            <i class="fa-solid fa-cloud-arrow-up"></i>
            <h4>Click or drag files here to share</h4>
            <p>Files will automatically download for all devices in this room.</p>
            <input type="file" id="file-input" style="display: none;" multiple onchange="app.handleFileUpload(event)">
        `;
    },

    _formatSpeed(bytesPerSec) {
        if (bytesPerSec >= 1024 * 1024) return (bytesPerSec / (1024 * 1024)).toFixed(1) + ' MB/s';
        if (bytesPerSec >= 1024) return (bytesPerSec / 1024).toFixed(0) + ' KB/s';
        return bytesPerSec.toFixed(0) + ' B/s';
    },

    _formatTime(secs) {
        if (secs >= 3600) return Math.floor(secs / 3600) + 'h ' + Math.floor((secs % 3600) / 60) + 'm';
        if (secs >= 60)   return Math.floor(secs / 60) + 'm ' + Math.floor(secs % 60) + 's';
        return Math.floor(secs) + 's';
    }
};

document.addEventListener('DOMContentLoaded', () => app.init());

window.addEventListener('beforeunload', () => {
    if (app.currentRoomId) {
        fetch('api/action.php?action=leave_room', {
            method: 'POST',
            keepalive: true,
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({ 
                room_id: app.currentRoomId, 
                device_id: app.deviceId 
            })
        });
    }
});
