import sys
import os
import socket
import qrcode
from io import BytesIO
from PIL import Image, ImageQt
from PySide6.QtWidgets import (QApplication, QMainWindow, QWidget, QVBoxLayout, 
                             QHBoxLayout, QPushButton, QLabel, QFrame, 
                             QListWidget, QListWidgetItem, QGraphicsDropShadowEffect)
from PySide6.QtCore import Qt, QThread, Signal, QSize, Property, QPropertyAnimation, QEasingCurve
from PySide6.QtGui import QPixmap, QFont, QColor, QIcon, QImage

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

class ModernWindow(QMainWindow):
    def __init__(self):
        super().__init__()
        self.setWindowTitle("mshare - Local Share Server")
        self.setMinimumSize(500, 700)
        
        # Determine local IP
        self.local_ip = self.get_local_ip()
        self.port = 9999
        self.share_url = f"http://{self.local_ip}:{self.port}"
        
        self.server_thread = None
        self.init_ui()
        self.apply_styles()
        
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
        main_layout.setContentsMargins(30, 30, 30, 30)
        main_layout.setSpacing(20)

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

        # Main Card
        self.card = QFrame()
        self.card.setObjectName("mainCard")
        card_layout = QVBoxLayout(self.card)
        card_layout.setContentsMargins(20, 20, 20, 20)
        card_layout.setSpacing(15)

        self.qr_label = QLabel()
        self.qr_label.setAlignment(Qt.AlignCenter)
        self.qr_label.setFixedSize(250, 250)
        self.qr_label.setObjectName("qrLabel")
        self.qr_label.setContentsMargins(10, 10, 10, 10)
        self.qr_label.setStyleSheet("background: white; border-radius: 12px;")
        
        qr_container = QHBoxLayout()
        qr_container.addStretch()
        qr_container.addWidget(self.qr_label)
        qr_container.addStretch()
        card_layout.addLayout(qr_container)

        self.info_label = QLabel("Start server to generate QR code")
        self.info_label.setAlignment(Qt.AlignCenter)
        self.info_label.setObjectName("infoLabel")
        card_layout.addWidget(self.info_label)

        self.start_btn = QPushButton("Start Server")
        self.start_btn.setCheckable(True)
        self.start_btn.setFixedHeight(50)
        self.start_btn.clicked.connect(self.toggle_server)
        card_layout.addWidget(self.start_btn)

        main_layout.addWidget(self.card)

        # Recent Activity
        activity_label = QLabel("Recent Uploads")
        activity_label.setObjectName("sectionLabel")
        main_layout.addWidget(activity_label)

        self.file_list = QListWidget()
        self.file_list.setObjectName("fileList")
        main_layout.addWidget(self.file_list)

        # Footer
        footer = QHBoxLayout()
        self.open_btn = QPushButton("📁 Open Uploads")
        self.open_btn.setFixedHeight(40)
        self.open_btn.clicked.connect(self.open_folder)
        footer.addWidget(self.open_btn)
        
        main_layout.addLayout(footer)

        # Initial state
        self.qr_label.setVisible(False)

    def apply_styles(self):
        self.setStyleSheet("""
            QMainWindow {
                background-color: #0f172a;
            }
            #titleLabel {
                font-size: 28px;
                font-weight: bold;
                color: #f8fafc;
            }
            #statusBadge {
                background-color: #ef4444;
                color: white;
                padding: 4px 12px;
                border-radius: 12px;
                font-weight: bold;
                font-size: 11px;
            }
            #statusBadge.online {
                background-color: #22c55e;
            }
            #mainCard {
                background-color: #1e293b;
                border-radius: 20px;
                border: 1px solid #334155;
            }
            #infoLabel {
                color: #94a3b8;
                font-size: 14px;
            }
            QPushButton {
                background: qlineargradient(x1:0, y1:0, x2:1, y2:1, stop:0 #6366f1, stop:1 #4f46e5);
                border: none;
                border-radius: 12px;
                color: white;
                font-weight: bold;
                font-size: 15px;
            }
            QPushButton:hover {
                background: qlineargradient(x1:0, y1:0, x2:1, y2:1, stop:0 #818cf8, stop:1 #6366f1);
            }
            QPushButton:pressed {
                background: #4338ca;
            }
            QPushButton:checked {
                background: #334155;
                color: #f8fafc;
                border: 1px solid #475569;
            }
            #sectionLabel {
                color: #cbd5e1;
                font-weight: bold;
                font-size: 16px;
                margin-top: 10px;
            }
            #fileList {
                background: #1e293b;
                border: 1px solid #334155;
                border-radius: 12px;
                padding: 5px;
                color: #f1f5f9;
            }
            QListWidget::item {
                padding: 8px;
                border-bottom: 1px solid #334155;
            }
            QListWidget::item:last {
                border-bottom: none;
            }
        """)

    def generate_qr(self, data):
        qr = qrcode.QRCode(version=1, box_size=10, border=1)
        qr.add_data(data)
        qr.make(fit=True)
        img = qr.make_image(fill_color="black", back_color="white")
        
        # Convert PIL image to QPixmap
        buffer = BytesIO()
        img.save(buffer, format="PNG")
        qimage = QImage.fromData(buffer.getvalue())
        return QPixmap.fromImage(qimage)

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
        self.info_label.setText("Start server to generate QR code")
        self.start_btn.setText("Start Server")

    def closeEvent(self, event):
        stop_server()
        event.accept()

    def start_server(self):
        self.server_thread = ServerThread(port=self.port)
        self.server_thread.file_uploaded.connect(self.on_file_received)
        self.server_thread.start()
        
        # Update UI
        self.status_badge.setText("ONLINE")
        self.status_badge.setProperty("class", "online")
        self.status_badge.style().unpolish(self.status_badge)
        self.status_badge.style().polish(self.status_badge)
        
        self.qr_label.setPixmap(self.generate_qr(self.share_url))
        self.qr_label.setVisible(True)
        
        self.info_label.setText(f"Scan QR to visit:\n{self.share_url}")
        self.start_btn.setText("Stop Server (Exit)")
        
    def on_file_received(self, filename):
        item = QListWidgetItem(f"✓ {filename}")
        self.file_list.insertItem(0, item)
        # Use a notification-like sound or visual hint?
        
    def open_folder(self):
        upload_path = os.path.join(os.getcwd(), 'mshare_uploads')
        if not os.path.exists(upload_path):
            os.makedirs(upload_path)
            
        if sys.platform == 'win32':
            os.startfile(upload_path)
        elif sys.platform == 'darwin':
            os.system(f'open "{upload_path}"')
        else:
            os.system(f'xdg-open "{upload_path}"')

if __name__ == "__main__":
    app = QApplication(sys.argv)
    window = ModernWindow()
    window.show()
    sys.exit(app.exec())
