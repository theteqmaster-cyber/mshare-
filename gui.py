import sys
import os
import socket
import qrcode
import shutil
from io import BytesIO
from PIL import Image, ImageQt
from PySide6.QtWidgets import (QApplication, QMainWindow, QWidget, QVBoxLayout, 
                             QHBoxLayout, QPushButton, QLabel, QFrame, 
                             QListWidget, QListWidgetItem, QGraphicsDropShadowEffect,
                             QFileDialog)
from PySide6.QtCore import Qt, QThread, Signal, QSize, Property, QPropertyAnimation, QEasingCurve, QTimer
from PySide6.QtGui import QPixmap, QFont, QColor, QIcon, QImage, QDragEnterEvent, QDropEvent

from server import run_server, stop_server

class ServerThread(QThread):
    file_uploaded = Signal(str)
    
    def __init__(self, host='0.0.0.0', port=9999):
        super().__init__()
        self.host = host
        self.port = port
        
    def run(self):
        run_server(host=self.host, port=self.port, callback=self.on_upload)
        
    def on_upload(self, filename):
        self.file_uploaded.emit(filename)

class FileItemWidget(QWidget):
    delete_clicked = Signal(str)

    def __init__(self, filename, size_str, parent=None):
        super().__init__(parent)
        layout = QHBoxLayout(self)
        layout.setContentsMargins(10, 5, 10, 5)
        layout.setSpacing(15)

        # File Icon/Emoji
        icon_label = QLabel("📄")
        icon_label.setStyleSheet("font-size: 16px;")
        layout.addWidget(icon_label)

        # File Info
        info_layout = QVBoxLayout()
        info_layout.setSpacing(2)
        
        name_label = QLabel(filename)
        name_label.setStyleSheet("font-weight: 600; color: #f1f5f9; font-size: 13px;")
        name_label.setWordWrap(True)
        
        size_label = QLabel(size_str)
        size_label.setStyleSheet("color: #64748b; font-size: 11px;")
        
        info_layout.addWidget(name_label)
        info_layout.addWidget(size_label)
        layout.addLayout(info_layout, 1)

        # Delete Button
        self.del_btn = QPushButton("✕")
        self.del_btn.setFixedSize(30, 30)
        self.del_btn.setCursor(Qt.PointingHandCursor)
        self.del_btn.setStyleSheet("""
            QPushButton {
                background-color: rgba(239, 68, 68, 0.1);
                color: #ef4444;
                border: 1px solid rgba(239, 68, 68, 0.2);
                border-radius: 8px;
                font-size: 14px;
                font-weight: bold;
            }
            QPushButton:hover {
                background-color: #ef4444;
                color: white;
            }
        """)
        self.del_btn.clicked.connect(lambda: self.delete_clicked.emit(filename))
        layout.addWidget(self.del_btn)

class ModernWindow(QMainWindow):
    def __init__(self):
        super().__init__()
        self.setWindowTitle("mshare - Desktop Engine")
        self.setMinimumSize(540, 780)
        
        # Enable Drag and Drop
        self.setAcceptDrops(True)
        
        # Shared directory
        self.shared_dir = os.path.join(os.getcwd(), 'm_shared')
        if not os.path.exists(self.shared_dir):
            os.makedirs(self.shared_dir)
            
        # Determine local IP
        self.local_ip = self.get_local_ip()
        self.port = 9999
        self.share_url = f"http://{self.local_ip}:{self.port}"
        
        self.server_thread = None
        self.last_files = []
        self.init_ui()
        self.apply_styles()
        
        # Timer for refreshing file list
        self.refresh_timer = QTimer()
        self.refresh_timer.timeout.connect(self.refresh_file_list)
        self.refresh_timer.start(5000) # Every 5 seconds

    def get_local_ip(self):
        try:
            s = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
            s.settimeout(0)
            s.connect(('8.8.8.8', 1))
            ip = s.getsockname()[0]
            s.close()
            return ip
        except Exception:
            return socket.gethostbyname(socket.gethostname())

    def init_ui(self):
        central_widget = QWidget()
        self.setCentralWidget(central_widget)
        main_layout = QVBoxLayout(central_widget)
        main_layout.setContentsMargins(40, 40, 40, 40)
        main_layout.setSpacing(25)

        # Header
        header = QFrame()
        header_layout = QHBoxLayout(header)
        header_layout.setContentsMargins(0, 0, 0, 0)
        
        title_label = QLabel("mshare")
        title_label.setObjectName("titleLabel")
        header_layout.addWidget(title_label)
        
        header_layout.addStretch()
        
        self.status_badge = QLabel("OFFLINE")
        self.status_badge.setObjectName("statusBadge")
        header_layout.addWidget(self.status_badge)
        
        main_layout.addWidget(header)

        # Main Card (Server Control)
        self.card = QFrame()
        self.card.setObjectName("mainCard")
        card_layout = QVBoxLayout(self.card)
        card_layout.setContentsMargins(30, 30, 30, 30)
        card_layout.setSpacing(20)

        self.qr_label = QLabel()
        self.qr_label.setAlignment(Qt.AlignCenter)
        self.qr_label.setFixedSize(260, 260)
        self.qr_label.setObjectName("qrLabel")
        self.qr_label.setStyleSheet("background: white; border-radius: 20px; padding: 15px;")
        
        qr_container = QHBoxLayout()
        qr_container.addStretch()
        qr_container.addWidget(self.qr_label)
        qr_container.addStretch()
        card_layout.addLayout(qr_container)

        self.info_label = QLabel("Start server to enable file sharing")
        self.info_label.setAlignment(Qt.AlignCenter)
        self.info_label.setObjectName("infoLabel")
        card_layout.addWidget(self.info_label)

        self.start_btn = QPushButton("Start Engine")
        self.start_btn.setCheckable(True)
        self.start_btn.setFixedHeight(60)
        self.start_btn.clicked.connect(self.toggle_server)
        card_layout.addWidget(self.start_btn)

        main_layout.addWidget(self.card)

        # Vault Monitor
        activity_header = QHBoxLayout()
        activity_label = QLabel("Shared Vault")
        activity_label.setObjectName("sectionLabel")
        activity_header.addWidget(activity_label)
        activity_header.addStretch()
        
        self.count_label = QLabel("0 files")
        self.count_label.setObjectName("countLabel")
        activity_header.addWidget(self.count_label)
        
        main_layout.addLayout(activity_header)

        self.file_list = QListWidget()
        self.file_list.setObjectName("fileList")
        main_layout.addWidget(self.file_list)

        # Drop Zone Hint
        self.drop_hint = QLabel("Drag files here to share")
        self.drop_hint.setAlignment(Qt.AlignCenter)
        self.drop_hint.setObjectName("dropHint")
        main_layout.addWidget(self.drop_hint)

        # Footer Actions
        footer = QHBoxLayout()
        self.open_btn = QPushButton("📁 Open shared folder")
        self.open_btn.setFixedHeight(45)
        self.open_btn.setObjectName("footerBtn")
        self.open_btn.clicked.connect(self.open_folder)
        footer.addWidget(self.open_btn)
        
        main_layout.addLayout(footer)

        # Initial state
        self.qr_label.setVisible(False)
        self.refresh_file_list()

    def apply_styles(self):
        self.setStyleSheet("""
            QMainWindow {
                background-color: #030712;
            }
            #titleLabel {
                font-size: 32px;
                font-weight: 700;
                color: #ffffff;
                letter-spacing: -1px;
            }
            #statusBadge {
                background-color: #ef4444;
                color: white;
                padding: 5px 15px;
                border-radius: 12px;
                font-weight: 700;
                font-size: 10px;
            }
            #statusBadge.online {
                background-color: #10b981;
            }
            #mainCard {
                background-color: #111827;
                border-radius: 30px;
                border: 1px solid rgba(255, 255, 255, 0.05);
            }
            #infoLabel {
                color: #94a3b8;
                font-size: 14px;
                font-weight: 500;
            }
            #countLabel {
                color: #6366f1;
                font-weight: 700;
                font-size: 13px;
            }
            QPushButton {
                background: qlineargradient(x1:0, y1:0, x2:1, y2:1, stop:0 #6366f1, stop:1 #8b5cf6);
                border: none;
                border-radius: 18px;
                color: white;
                font-weight: 700;
                font-size: 16px;
            }
            QPushButton:hover {
                background: qlineargradient(x1:0, y1:0, x2:1, y2:1, stop:0 #818cf8, stop:1 #a78bfa);
            }
            QPushButton:pressed {
                background: #4f46e5;
            }
            QPushButton:checked {
                background: #1f2937;
                color: #94a3b8;
                border: 1px solid #374151;
            }
            #sectionLabel {
                color: #f1f5f9;
                font-weight: 700;
                font-size: 18px;
            }
            #fileList {
                background: #111827;
                border: 1px solid rgba(255, 255, 255, 0.05);
                border-radius: 20px;
                padding: 5px;
                color: #cbd5e1;
                outline: none;
            }
            QListWidget::item {
                background: transparent;
                border: none;
            }
            #dropHint {
                color: #4b5563;
                font-style: italic;
                font-size: 12px;
                margin-top: -10px;
            }
            #footerBtn {
                background: rgba(255, 255, 255, 0.05);
                color: #94a3b8;
                font-size: 13px;
                border: 1px solid rgba(255, 255, 255, 0.1);
            }
        """)

    def generate_qr(self, data):
        qr = qrcode.QRCode(version=1, box_size=10, border=1)
        qr.add_data(data)
        qr.make(fit=True)
        img = qr.make_image(fill_color="#030712", back_color="white")
        
        buffer = BytesIO()
        img.save(buffer, format="PNG")
        qimage = QImage.fromData(buffer.getvalue())
        return QPixmap.fromImage(qimage)

    def format_size(self, bytes):
        for unit in ['B', 'KB', 'MB', 'GB']:
            if bytes < 1024:
                return f"{bytes:.1f} {unit}"
            bytes /= 1024
        return f"{bytes:.1f} TB"

    def refresh_file_list(self):
        if not os.path.exists(self.shared_dir):
            return
            
        current_files = os.listdir(self.shared_dir)
        current_files.sort(key=lambda x: os.path.getmtime(os.path.join(self.shared_dir, x)) if os.path.isfile(os.path.join(self.shared_dir, x)) else 0, reverse=True)
        
        # We only refresh if the file list has actually changed (count or names)
        if current_files != self.last_files:
            self.file_list.clear()
            count = 0
            for f in current_files:
                file_path = os.path.join(self.shared_dir, f)
                if os.path.isfile(file_path):
                    size = os.path.getsize(file_path)
                    
                    item = QListWidgetItem(self.file_list)
                    widget = FileItemWidget(f, self.format_size(size))
                    widget.delete_clicked.connect(self.delete_file)
                    
                    item.setSizeHint(widget.sizeHint())
                    self.file_list.addItem(item)
                    self.file_list.setItemWidget(item, widget)
                    count += 1
            self.count_label.setText(f"{count} files")
            self.last_files = current_files

    def delete_file(self, filename):
        try:
            file_path = os.path.join(self.shared_dir, filename)
            if os.path.exists(file_path):
                os.remove(file_path)
                self.refresh_file_list()
        except Exception as e:
            print(f"Error deleting file: {e}")

    def dragEnterEvent(self, event: QDragEnterEvent):
        if event.mimeData().hasUrls():
            event.acceptProposedAction()
            self.drop_hint.setText("Release to share these files!")
            self.drop_hint.setStyleSheet("color: #6366f1; font-weight: bold;")

    def dragLeaveEvent(self, event):
        self.drop_hint.setText("Drag files here to share")
        self.drop_hint.setStyleSheet("color: #4b5563;")

    def dropEvent(self, event: QDropEvent):
        urls = event.mimeData().urls()
        for url in urls:
            file_path = url.toLocalFile()
            if os.path.isfile(file_path):
                try:
                    dest_path = os.path.join(self.shared_dir, os.path.basename(file_path))
                    if os.path.abspath(file_path) != os.path.abspath(dest_path):
                        shutil.copy2(file_path, dest_path)
                except Exception as e:
                    print(f"Error copying file: {e}")
        
        self.drop_hint.setText("Files added successfully!")
        self.drop_hint.setStyleSheet("color: #10b981; font-weight: bold;")
        QTimer.singleShot(2000, lambda: self.dragLeaveEvent(None))
        self.refresh_file_list()

    def toggle_server(self, checked):
        if checked:
            self.start_server()
        else:
            stop_server()
            self.reset_ui()
            
    def reset_ui(self):
        self.status_badge.setText("OFFLINE")
        self.status_badge.setProperty("class", "")
        self.status_badge.style().unpolish(self.status_badge)
        self.status_badge.style().polish(self.status_badge)
        self.qr_label.setVisible(False)
        self.info_label.setText("Start server to enable file sharing")
        self.start_btn.setText("Start Engine")

    def closeEvent(self, event):
        stop_server()
        event.accept()

    def start_server(self):
        self.server_thread = ServerThread(port=self.port)
        self.server_thread.file_uploaded.connect(self.on_file_received)
        self.server_thread.start()
        
        self.status_badge.setText("ONLINE")
        self.status_badge.setProperty("class", "online")
        self.status_badge.style().unpolish(self.status_badge)
        self.status_badge.style().polish(self.status_badge)
        
        self.qr_label.setPixmap(self.generate_qr(self.share_url).scaled(230, 230, Qt.KeepAspectRatio, Qt.SmoothTransformation))
        self.qr_label.setVisible(True)
        
        self.info_label.setText(f"Scan QR to connect:\n{self.share_url}")
        self.start_btn.setText("Stop Engine (Exit)")
        
    def on_file_received(self, filename):
        self.refresh_file_list()
        
    def open_folder(self):
        if not os.path.exists(self.shared_dir):
            os.makedirs(self.shared_dir)
            
        if sys.platform == 'win32':
            os.startfile(self.shared_dir)
        elif sys.platform == 'darwin':
            os.system(f'open "{self.shared_dir}"')
        else:
            os.system(f'xdg-open "{self.shared_dir}"')

if __name__ == "__main__":
    app = QApplication(sys.argv)
    window = ModernWindow()
    window.show()
    sys.exit(app.exec())
