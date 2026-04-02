import sys
import os
from PySide6.QtWidgets import QApplication
from gui import ModernWindow

def main():
    # Ensure current directory is the project directory
    os.chdir(os.path.dirname(os.path.abspath(__file__)))
    
    # Create upload directory
    upload_dir = os.path.join(os.getcwd(), 'mshare_uploads')
    if not os.path.exists(upload_dir):
        os.makedirs(upload_dir)
        
    app = QApplication(sys.argv)
    app.setApplicationName("mshare")
    
    window = ModernWindow()
    window.show()
    
    sys.exit(app.exec())

if __name__ == "__main__":
    main()
