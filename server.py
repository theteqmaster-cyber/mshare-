import os
from flask import Flask, render_template, request, jsonify, send_from_directory
from werkzeug.utils import secure_filename
from PIL import Image
import logging

# Disable default flask logging to keep console clean
log = logging.getLogger('werkzeug')
log.setLevel(logging.ERROR)

import sys

def get_resource_path(relative_path):
    """ Get absolute path to resource, works for dev and for PyInstaller """
    try:
        # PyInstaller creates a temp folder and stores path in _MEIPASS
        base_path = sys._MEIPASS
    except Exception:
        base_path = os.path.abspath(".")
    return os.path.join(base_path, relative_path)

# Configure Flask with the correct template folder
app = Flask(__name__, template_folder=get_resource_path('templates'))

# Configure shared folder
UPLOAD_FOLDER = os.path.join(os.getcwd(), 'm_shared')
if not os.path.exists(UPLOAD_FOLDER):
    os.makedirs(UPLOAD_FOLDER)

app.config['UPLOAD_FOLDER'] = UPLOAD_FOLDER
app.config['MAX_CONTENT_LENGTH'] = 1000 * 1024 * 1024  # 1GB limit

from werkzeug.serving import make_server
import threading

@app.route('/mstreamer')
def mstreamer():
    return render_template('mstreamer.html')

@app.route('/list-videos')
def list_videos():
    video_extensions = {'.mp4', '.mkv', '.webm', '.mov', '.avi'}
    videos = []
    if os.path.exists(app.config['UPLOAD_FOLDER']):
        for filename in os.listdir(app.config['UPLOAD_FOLDER']):
            if any(filename.lower().endswith(ext) for ext in video_extensions):
                path = os.path.join(app.config['UPLOAD_FOLDER'], filename)
                if os.path.isfile(path):
                    videos.append({
                        'name': filename,
                        'size': os.path.getsize(path),
                        'time': os.path.getmtime(path)
                    })
        videos.sort(key=lambda x: x['time'], reverse=True)
    return jsonify(videos)

@app.route('/stream-video/<path:filename>')
def stream_video(filename):
    return send_from_directory(app.config['UPLOAD_FOLDER'], filename)

@app.route('/')
def index():
    return render_template('index.html')

@app.route('/list-files')
def list_files():
    files = []
    if os.path.exists(app.config['UPLOAD_FOLDER']):
        for filename in os.listdir(app.config['UPLOAD_FOLDER']):
            path = os.path.join(app.config['UPLOAD_FOLDER'], filename)
            if os.path.isfile(path):
                files.append({
                    'name': filename,
                    'size': os.path.getsize(path),
                    'time': os.path.getmtime(path)
                })
        # Sort by most recent
        files.sort(key=lambda x: x['time'], reverse=True)
    return jsonify(files)

@app.route('/download/<path:filename>')
def download_file(filename):
    return send_from_directory(app.config['UPLOAD_FOLDER'], filename, as_attachment=True)

@app.route('/thumbnail/<path:filename>')
def get_thumbnail(filename):
    thumb_dir = os.path.join(app.config['UPLOAD_FOLDER'], '.thumbnails')
    if not os.path.exists(thumb_dir):
        os.makedirs(thumb_dir, exist_ok=True)
        
    source_path = os.path.join(app.config['UPLOAD_FOLDER'], filename)
    if not os.path.exists(source_path):
        return jsonify({'error': 'File not found'}), 404
        
    thumb_path = os.path.join(thumb_dir, filename)
    
    # If thumbnail exists and is newer than source, serve it
    if os.path.exists(thumb_path) and os.path.getmtime(thumb_path) >= os.path.getmtime(source_path):
        return send_from_directory(thumb_dir, filename)
        
    # Generate thumbnail
    try:
        with Image.open(source_path) as img:
            # Convert to RGB if necessary (e.g. for RGBA/CMYK PNGs)
            if img.mode != 'RGB':
                img = img.convert('RGB')
            img.thumbnail((200, 200))
            img.save(thumb_path, "JPEG", quality=85)
        return send_from_directory(thumb_dir, filename)
    except Exception:
        return jsonify({'error': 'Cannot generate thumbnail'}), 404

@app.route('/upload', methods=['POST'])
def upload_file():
    if 'files' not in request.files:
        return jsonify({'error': 'No files part'}), 400
    
    files = request.files.getlist('files')
    if not files or files[0].filename == '':
        return jsonify({'error': 'No selected files'}), 400
    
    uploaded_files = []
    for file in files:
        if file:
            filename = secure_filename(file.filename)
            save_path = os.path.join(app.config['UPLOAD_FOLDER'], filename)
            
            # If file exists, append a counter
            base, ext = os.path.splitext(filename)
            counter = 1
            while os.path.exists(save_path):
                filename = f"{base}_{counter}{ext}"
                save_path = os.path.join(app.config['UPLOAD_FOLDER'], filename)
                counter += 1
            
            file.save(save_path)
            uploaded_files.append(filename)
            
            if on_file_uploaded:
                on_file_uploaded(filename)
                
    return jsonify({'message': f'Successfully uploaded {len(uploaded_files)} files', 'files': uploaded_files}), 200

# Callback for GUI notification
on_file_uploaded = None
_server = None

@app.context_processor
def inject_globals():
    return {'on_file_uploaded': on_file_uploaded}

class ServerThread(threading.Thread):
    def __init__(self, app, host, port):
        threading.Thread.__init__(self)
        self.server = make_server(host, port, app)
        self.ctx = app.app_context()
        self.ctx.push()

    def run(self):
        print(f" * Server starting on http://{self.server.host}:{self.server.port}")
        self.server.serve_forever()

    def shutdown(self):
        self.server.shutdown()

def run_server(host='0.0.0.0', port=9999, callback=None):
    global on_file_uploaded, _server
    on_file_uploaded = callback
    
    if _server:
        _server.shutdown()
        
    _server = ServerThread(app, host, port)
    _server.start()
    return _server

def stop_server():
    global _server
    if _server:
        _server.shutdown()
        _server = None

if __name__ == '__main__':
    s = run_server()
    # For standalone testing, you can input something to stop it
    input("Press Enter to stop server...")
    stop_server()
