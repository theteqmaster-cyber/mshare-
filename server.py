import os
from flask import Flask, render_template, request, jsonify
from werkzeug.utils import secure_filename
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

# Configure upload folder
UPLOAD_FOLDER = os.path.join(os.getcwd(), 'mshare_uploads')
if not os.path.exists(UPLOAD_FOLDER):
    os.makedirs(UPLOAD_FOLDER)

app.config['UPLOAD_FOLDER'] = UPLOAD_FOLDER
app.config['MAX_CONTENT_LENGTH'] = 500 * 1024 * 1024  # 500MB limit

from werkzeug.serving import make_server
import threading

@app.route('/')
def index():
    return render_template('index.html')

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
