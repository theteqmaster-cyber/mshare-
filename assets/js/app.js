const app = {
    deviceId: null,
    deviceName: null,
    currentRoomId: null,
    pollInterval: null,
    downloadedFiles: new Set(),
    state: { rooms: [] },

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

        const grid = document.getElementById('rooms-grid');
        grid.innerHTML = '';

        if (!this.state.rooms || this.state.rooms.length === 0) {
            grid.innerHTML = '<p style="color: var(--text-secondary); grid-column: 1/-1;">No active rooms. Create one to start sharing!</p>';
            return;
        }

        this.state.rooms.forEach(room => {
            const isFull = room.devices.length >= room.max_devices;
            const card = document.createElement('div');
            card.className = 'room-card glass-panel';
            card.innerHTML = `
                <h3><i class="fa-solid fa-door-open"></i> ${room.name}</h3>
                <p>${room.files.length} file(s) shared</p>
                <div class="room-meta">
                    <span><i class="fa-solid fa-users"></i> ${room.devices.length} / ${room.max_devices}</span>
                    <span style="color: ${isFull ? '#ef4444' : '#10b981'}">${isFull ? 'Full' : 'Available'}</span>
                </div>
            `;
            if (!isFull) {
                card.onclick = () => this.joinRoom(room.id);
            } else {
                card.style.opacity = '0.7';
                card.style.cursor = 'not-allowed';
            }
            grid.appendChild(card);
        });
    },

    renderRoomView() {
        document.getElementById('house-view').style.display = 'none';
        document.getElementById('room-view').style.display = 'block';

        const room = this.state.rooms.find(r => r.id === this.currentRoomId);
        if (!room) {
            // Room was deleted or we were kicked
            this.currentRoomId = null;
            this.render();
            return;
        }

        document.getElementById('current-room-name').textContent = room.name;

        // Render Devices
        const devicesList = document.getElementById('devices-list');
        devicesList.innerHTML = '';
        room.devices.forEach(dev => {
            const el = document.createElement('div');
            el.className = 'device-item';
            const isMe = dev.id === this.deviceId;
            el.innerHTML = `
                <div class="status"></div>
                <div>
                    <div style="font-weight: 500;">${dev.name} ${isMe ? '(You)' : ''}</div>
                </div>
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
            filesList.innerHTML = '<p style="color: var(--text-secondary); text-align: center; padding: 2rem 0;">No files shared yet.</p>';
        } else {
            // Sort by timestamp desc (newest first)
            const sortedFiles = [...room.files].sort((a,b) => b.timestamp - a.timestamp);
            
            sortedFiles.forEach(file => {
                const el = document.createElement('div');
                el.className = 'file-item';
                
                // Format size
                let sizeStr = file.size + ' B';
                if (file.size > 1024*1024) sizeStr = (file.size / (1024*1024)).toFixed(2) + ' MB';
                else if (file.size > 1024) sizeStr = (file.size / 1024).toFixed(2) + ' KB';

                el.innerHTML = `
                    <div class="file-info">
                        <i class="fa-solid fa-file file-icon"></i>
                        <div class="file-details">
                            <h4>${file.name}</h4>
                            <p>${sizeStr} • from ${file.sender_name}</p>
                        </div>
                    </div>
                    <button class="btn btn-secondary" onclick="app.downloadFile('${file.id}')">
                        <i class="fa-solid fa-download"></i>
                    </button>
                `;
                filesList.appendChild(el);

                // Auto Download Logic
                // If it's a new file and we didn't send it, download it
                if (file.sender_id !== this.deviceId && !this.downloadedFiles.has(file.id)) {
                    this.downloadedFiles.add(file.id);
                    this.downloadFile(file.id);
                }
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
                // Clear downloaded memory for new room? Actually yes, we only auto-download files sent *after* we join, or maybe we want to auto-download existing ones? The user said "the files still remain in the room in case they want to download again", and "once 2 devices are in the same room it means they want the files, so we do like this if a device sends files the rest receive them and the files start auto downloading". 
                // So if we just join, we probably shouldn't auto-download everything right away? Actually, to be safe, we'll mark all currently existing files in this room as "already downloaded/seen" so we don't trigger 100 downloads on join.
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
        if (!confirm('Are you sure you want to delete all files in this room? This cannot be undone.')) return;
        
        try {
            const res = await fetch('api/action.php?action=clean_room', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({ room_id: this.currentRoomId })
            });
            const data = await res.json();
            if (data.success) {
                this.pollState(); // refresh immediately
            } else {
                alert('Failed to clean room: ' + data.error);
            }
        } catch(e) { console.error(e); }
    },

    downloadFile(fileId) {
        const url = `api/download.php?room_id=${this.currentRoomId}&file_id=${fileId}`;
        const a = document.createElement('a');
        a.href = url;
        a.download = '';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
    },

    async handleFileUpload(e) {
        const files = e.target.files;
        if (files.length === 0) return;
        this.uploadFile(files[0]);
    },

    setupDragAndDrop() {
        const zone = document.getElementById('upload-zone');
        if(!zone) return;

        ['dragenter', 'dragover', 'dragleave', 'drop'].forEach(eventName => {
            zone.addEventListener(eventName, preventDefaults, false);
        });

        function preventDefaults (e) {
            e.preventDefault();
            e.stopPropagation();
        }

        ['dragenter', 'dragover'].forEach(eventName => {
            zone.addEventListener(eventName, () => zone.classList.add('dragover'), false);
        });

        ['dragleave', 'drop'].forEach(eventName => {
            zone.addEventListener(eventName, () => zone.classList.remove('dragover'), false);
        });

        zone.addEventListener('drop', (e) => {
            const dt = e.dataTransfer;
            const files = dt.files;
            if (files.length > 0) this.uploadFile(files[0]);
        }, false);
    },

    async uploadFile(file) {
        if (!this.currentRoomId) return;

        const formData = new FormData();
        formData.append('file', file);
        formData.append('room_id', this.currentRoomId);
        formData.append('device_id', this.deviceId);
        formData.append('device_name', this.deviceName);

        const zone = document.getElementById('upload-zone');
        const origHtml = zone.innerHTML;
        zone.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i><h4>Uploading...</h4>';
        zone.style.pointerEvents = 'none';

        try {
            const res = await fetch('api/upload.php', {
                method: 'POST',
                body: formData
            });
            const data = await res.json();
            if (data.success) {
                // Instantly mark as downloaded by us so we don't redownload our own file
                this.downloadedFiles.add(data.file_id);
                this.pollState(); // refresh
            } else {
                alert('Upload failed: ' + data.error);
            }
        } catch(e) {
            console.error(e);
            alert('Upload error');
        } finally {
            zone.innerHTML = origHtml;
            zone.style.pointerEvents = 'auto';
            document.getElementById('file-input').value = ''; // reset input
        }
    }
};

// Initialize app when DOM is loaded
document.addEventListener('DOMContentLoaded', () => app.init());

// Optional: leave room when closing tab
window.addEventListener('beforeunload', () => {
    if (app.currentRoomId) {
        // Use keepalive for reliable beacon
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
