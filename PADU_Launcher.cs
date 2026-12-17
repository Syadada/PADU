using System;
using System.IO;
using System.Diagnostics;
using System.Drawing;
using System.Net;
using System.Net.Sockets;
using System.Threading;
using System.Text;
using System.Windows.Forms;
using System.Runtime.InteropServices;

namespace PaduLauncher
{
    public class Program
    {
        public static bool SkipAutomaticUpdate;

        [STAThread]
        public static void Main(string[] args)
        {
            SkipAutomaticUpdate = args != null && Array.IndexOf(args, "--skip-update-once") >= 0;
            Application.EnableVisualStyles();
            Application.SetCompatibleTextRenderingDefault(false);
            Application.Run(new MainForm());
        }
    }

    public class MainForm : Form
    {
        [DllImport("psapi.dll")]
        private static extern int EmptyWorkingSet(IntPtr hwProc);

        private Process phpProcess;
        private bool allowLauncherExit = false;
        private int serverPort = 8000;
        private string projectDir;
        private string phpBinary;
        private string pythonBinary;
        private NotifyIcon trayIcon;
        private Label lblStatus;
        private Label lblUrl;
        private Button btnOpenBrowser;
        private Button btnOpenExport;
        private Button btnOpenLogs;
        private Button btnClearCache;
        private Button btnStopExit;
        private string updateNotice = "";
        private bool updateHandoff;

        public MainForm()
        {
            InitializeProjectPaths();
            InitializeComponent();
            StartServerInBackground();
        }

        private void InitializeProjectPaths()
        {
            projectDir = AppDomain.CurrentDomain.BaseDirectory;
            if (!File.Exists(Path.Combine(projectDir, "artisan")))
            {
                // Try parent folder if inside a subfolder
                DirectoryInfo parentInfo = Directory.GetParent(projectDir);
                string parent = parentInfo != null ? parentInfo.FullName : null;
                if (parent != null && File.Exists(Path.Combine(parent, "artisan")))
                {
                    projectDir = parent;
                }
            }

            // Ensure required storage & cache directories exist
            string[] requiredDirs = new string[] {
                "storage\\framework\\cache\\data",
                "storage\\framework\\sessions",
                "storage\\framework\\views",
                "storage\\logs",
                "storage\\app\\public",
                "bootstrap\\cache",
                "src-dtsen",
                "src-export",
                "logs-transaksi",
                "scratch"
            };

            foreach (string relDir in requiredDirs)
            {
                string fullPath = Path.Combine(projectDir, relDir);
                if (!Directory.Exists(fullPath))
                {
                    try { Directory.CreateDirectory(fullPath); } catch {}
                }
            }

            // Detect PHP Binary
            phpBinary = FindPhpBinary();

            // Detect Python Binary
            pythonBinary = FindPythonBinary();
        }

        private string FindPhpBinary()
        {
            // 1. Local portable PHP in project folder
            string localPhp = Path.Combine(projectDir, "php", "php.exe");
            if (File.Exists(localPhp)) return localPhp;

            // 2. Laragon PHP candidates
            string[] laragonRoots = new string[] { @"C:\laragon\bin\php", @"D:\laragon\bin\php" };
            foreach (string root in laragonRoots)
            {
                if (Directory.Exists(root))
                {
                    string[] subdirs = Directory.GetDirectories(root, "php*");
                    foreach (string subdir in subdirs)
                    {
                        string exe = Path.Combine(subdir, "php.exe");
                        if (File.Exists(exe)) return exe;
                    }
                }
            }

            // 3. XAMPP PHP candidates
            string[] xamppPaths = new string[] { @"C:\xampp\php\php.exe", @"D:\xampp\php\php.exe" };
            foreach (string path in xamppPaths)
            {
                if (File.Exists(path)) return path;
            }

            // 4. Standalone C:\php\php.exe
            if (File.Exists(@"C:\php\php.exe")) return @"C:\php\php.exe";

            // 5. System PATH
            string sysPhp = FindInPath("php.exe");
            if (!string.IsNullOrEmpty(sysPhp)) return sysPhp;

            return null;
        }

        private string FindPythonBinary()
        {
            // 1. Local portable python
            string localPy = Path.Combine(projectDir, "python", "python.exe");
            if (File.Exists(localPy)) return localPy;

            // 2. System PATH python.exe or py.exe
            string sysPy = FindInPath("python.exe");
            if (!string.IsNullOrEmpty(sysPy)) return sysPy;

            return null;
        }

        private string FindInPath(string filename)
        {
            string envPath = Environment.GetEnvironmentVariable("PATH");
            if (string.IsNullOrEmpty(envPath)) return null;

            string[] paths = envPath.Split(';');
            foreach (string p in paths)
            {
                string cleanP = p.Trim();
                if (string.IsNullOrEmpty(cleanP)) continue;
                try
                {
                    string full = Path.Combine(cleanP, filename);
                    if (File.Exists(full)) return full;
                }
                catch {}
            }
            return null;
        }

        private int GetAvailablePort(int startingPort)
        {
            int[] candidates = new int[] { 8000, 8001, 8002, 8003, 8004, 8005, 8080, 8081, 8082, 8888, 9000 };
            foreach (int port in candidates)
            {
                if (IsPortAvailable(port)) return port;
            }
            return startingPort;
        }

        private bool IsPortAvailable(int port)
        {
            try
            {
                TcpListener listener = new TcpListener(IPAddress.Loopback, port);
                listener.Start();
                listener.Stop();
                return true;
            }
            catch
            {
                return false;
            }
        }

        private void InitializeComponent()
        {
            this.Text = "PADU - Pengolah dan Analisis Data Terpadu";
            this.Size = new Size(540, 400);
            this.StartPosition = FormStartPosition.CenterScreen;
            this.FormBorderStyle = FormBorderStyle.FixedSingle;
            this.MaximizeBox = false;
            this.BackColor = Color.FromArgb(15, 23, 42); // Slate 900
            this.ForeColor = Color.White;

            // Title Label
            Label lblTitle = new Label();
            lblTitle.Text = "PADU (DTSEN 2026)";
            lblTitle.Font = new Font("Segoe UI", 16, FontStyle.Bold);
            lblTitle.ForeColor = Color.FromArgb(56, 189, 248); // Sky 400
            lblTitle.Location = new Point(25, 20);
            lblTitle.AutoSize = true;
            this.Controls.Add(lblTitle);

            Label lblSubtitle = new Label();
            lblSubtitle.Text = "Pengolah & Analisis Data Terpadu • High-Performance Local Engine";
            lblSubtitle.Font = new Font("Segoe UI", 9, FontStyle.Regular);
            lblSubtitle.ForeColor = Color.FromArgb(148, 163, 184); // Slate 400
            lblSubtitle.Location = new Point(27, 52);
            lblSubtitle.AutoSize = true;
            this.Controls.Add(lblSubtitle);

            // Status Card Panel
            Panel cardPanel = new Panel();
            cardPanel.BackColor = Color.FromArgb(30, 41, 59); // Slate 800
            cardPanel.Location = new Point(25, 85);
            cardPanel.Size = new Size(475, 95);
            cardPanel.BorderStyle = BorderStyle.None;

            lblStatus = new Label();
            lblStatus.Text = "⏳ Menyiapkan server lokal...";
            lblStatus.Font = new Font("Segoe UI", 10, FontStyle.Bold);
            lblStatus.ForeColor = Color.FromArgb(250, 204, 21); // Yellow 400
            lblStatus.Location = new Point(15, 15);
            lblStatus.AutoSize = true;
            cardPanel.Controls.Add(lblStatus);

            lblUrl = new Label();
            lblUrl.Text = "Menghubungkan ke port jaringan...";
            lblUrl.Font = new Font("Consolas", 10, FontStyle.Regular);
            lblUrl.ForeColor = Color.FromArgb(203, 213, 225); // Slate 300
            lblUrl.Location = new Point(15, 45);
            lblUrl.AutoSize = true;
            cardPanel.Controls.Add(lblUrl);

            Label lblEngines = new Label();
            lblEngines.Text = "Runtime: PHP " + (phpBinary != null ? "(Tersedia)" : "(Tidak Ditemukan)") + " | DuckDB Python " + (pythonBinary != null ? "(Aktif)" : "(N/A)");
            lblEngines.Font = new Font("Segoe UI", 8, FontStyle.Italic);
            lblEngines.ForeColor = Color.FromArgb(100, 116, 139); // Slate 500
            lblEngines.Location = new Point(15, 70);
            lblEngines.AutoSize = true;
            cardPanel.Controls.Add(lblEngines);

            this.Controls.Add(cardPanel);

            // Buttons - Row 1
            btnOpenBrowser = new Button();
            btnOpenBrowser.Text = "🌐 Buka di Browser";
            btnOpenBrowser.Font = new Font("Segoe UI", 10, FontStyle.Bold);
            btnOpenBrowser.BackColor = Color.FromArgb(37, 99, 235); // Blue 600
            btnOpenBrowser.ForeColor = Color.White;
            btnOpenBrowser.FlatStyle = FlatStyle.Flat;
            btnOpenBrowser.FlatAppearance.BorderSize = 0;
            btnOpenBrowser.Location = new Point(25, 195);
            btnOpenBrowser.Size = new Size(230, 40);
            btnOpenBrowser.Cursor = Cursors.Hand;
            btnOpenBrowser.Click += (s, e) => OpenBrowser();
            this.Controls.Add(btnOpenBrowser);

            btnOpenExport = new Button();
            btnOpenExport.Text = "📁 Folder Hasil Export";
            btnOpenExport.Font = new Font("Segoe UI", 10, FontStyle.Bold);
            btnOpenExport.BackColor = Color.FromArgb(51, 65, 85); // Slate 700
            btnOpenExport.ForeColor = Color.White;
            btnOpenExport.FlatStyle = FlatStyle.Flat;
            btnOpenExport.FlatAppearance.BorderSize = 0;
            btnOpenExport.Location = new Point(270, 195);
            btnOpenExport.Size = new Size(230, 40);
            btnOpenExport.Cursor = Cursors.Hand;
            btnOpenExport.Click += (s, e) => OpenFolder("src-export");
            this.Controls.Add(btnOpenExport);

            // Buttons - Row 2
            btnOpenLogs = new Button();
            btnOpenLogs.Text = "📄 Log Transaksi (.txt)";
            btnOpenLogs.Font = new Font("Segoe UI", 9, FontStyle.Bold);
            btnOpenLogs.BackColor = Color.FromArgb(51, 65, 85);
            btnOpenLogs.ForeColor = Color.FromArgb(226, 232, 240);
            btnOpenLogs.FlatStyle = FlatStyle.Flat;
            btnOpenLogs.FlatAppearance.BorderSize = 0;
            btnOpenLogs.Location = new Point(25, 245);
            btnOpenLogs.Size = new Size(230, 36);
            btnOpenLogs.Cursor = Cursors.Hand;
            btnOpenLogs.Click += (s, e) => OpenFolder("logs-transaksi");
            this.Controls.Add(btnOpenLogs);

            btnClearCache = new Button();
            btnClearCache.Text = "🔄 Bersihkan Cache";
            btnClearCache.Font = new Font("Segoe UI", 9, FontStyle.Regular);
            btnClearCache.BackColor = Color.FromArgb(51, 65, 85);
            btnClearCache.ForeColor = Color.FromArgb(226, 232, 240);
            btnClearCache.FlatStyle = FlatStyle.Flat;
            btnClearCache.FlatAppearance.BorderSize = 0;
            btnClearCache.Location = new Point(270, 245);
            btnClearCache.Size = new Size(230, 36);
            btnClearCache.Cursor = Cursors.Hand;
            btnClearCache.Click += (s, e) => ClearCache();
            this.Controls.Add(btnClearCache);

            // Buttons - Row 3 (Stop & Clean Exit)
            btnStopExit = new Button();
            btnStopExit.Text = "🛑 Hentikan & Keluar (Pembersihan Bersih)";
            btnStopExit.Font = new Font("Segoe UI", 9, FontStyle.Bold);
            btnStopExit.BackColor = Color.FromArgb(153, 27, 27); // Red 800
            btnStopExit.ForeColor = Color.White;
            btnStopExit.FlatStyle = FlatStyle.Flat;
            btnStopExit.FlatAppearance.BorderSize = 0;
            btnStopExit.Location = new Point(25, 292);
            btnStopExit.Size = new Size(475, 40);
            btnStopExit.Cursor = Cursors.Hand;
            btnStopExit.Click += (s, e) => { allowLauncherExit = true; Application.Exit(); };
            this.Controls.Add(btnStopExit);

            // App Icon
            Icon appIco = null;
            string iconPath = Path.Combine(projectDir, "app_icon.ico");
            if (File.Exists(iconPath))
            {
                try { appIco = new Icon(iconPath); } catch {}
            }
            if (appIco != null)
            {
                this.Icon = appIco;
            }

            // System Tray
            trayIcon = new NotifyIcon();
            trayIcon.Text = "PADU - Server Data Terpadu";
            trayIcon.Icon = appIco != null ? appIco : SystemIcons.Application;
            trayIcon.Visible = true;
            trayIcon.DoubleClick += (s, e) => { this.Show(); this.WindowState = FormWindowState.Normal; this.BringToFront(); };

            ContextMenu trayMenu = new ContextMenu();
            trayMenu.MenuItems.Add("Buka di Browser", (s, e) => OpenBrowser());
            trayMenu.MenuItems.Add("Tampilkan Jendela Kontrol", (s, e) => { this.Show(); this.WindowState = FormWindowState.Normal; this.BringToFront(); });
            trayMenu.MenuItems.Add("-");
            trayMenu.MenuItems.Add("Hentikan & Keluar", (s, e) => { allowLauncherExit = true; Application.Exit(); });
            trayIcon.ContextMenu = trayMenu;

            this.Resize += (s, e) =>
            {
                if (this.WindowState == FormWindowState.Minimized)
                {
                    this.Hide();
                    trayIcon.ShowBalloonTip(2000, "PADU Berjalan", "Server tetap aktif di latar belakang. Klik ikon tray untuk membuka kembali.", ToolTipIcon.Info);
                }
            };

            this.FormClosing += (s, e) =>
            {
                if (!allowLauncherExit)
                {
                    e.Cancel = true;
                    this.Hide();
                    if (trayIcon != null) trayIcon.ShowBalloonTip(1800, "PADU tetap berjalan", "Launcher dan server tetap aktif di system tray.", ToolTipIcon.Info);
                    return;
                }
                if (!updateHandoff) StopServer();
                if (trayIcon != null)
                {
                    trayIcon.Visible = false;
                    trayIcon.Dispose();
                }
            };
        }

        private void StartServerInBackground()
        {
            Thread serverThread = new Thread(() =>
            {
              try
              {
                SetStartupStatus("Memeriksa update PADU", "Menghubungkan ke Git untuk memeriksa versi terbaru...", Color.FromArgb(37, 99, 235));
                try
                {
                    if (!Program.SkipAutomaticUpdate && TryStartAutoUpdateHandoff()) return;
                }
                catch (Exception updateException)
                {
                    updateNotice = "update tidak dapat diperiksa; versi lokal tetap dijalankan";
                    try
                    {
                        string logDir = Path.Combine(projectDir, "storage", "logs");
                        Directory.CreateDirectory(logDir);
                        File.AppendAllText(Path.Combine(logDir, "launcher-startup.log"), DateTime.Now.ToString("s") + " Pemeriksaan update dilewati: " + updateException.Message + Environment.NewLine);
                    }
                    catch {}
                }

                SetStartupStatus("Menyiapkan runtime", "Memeriksa PHP, Python, dan modul analitik...", Color.FromArgb(37, 99, 235));
                SetStartupStatus("Memeriksa runtime Windows", "Memeriksa komponen Visual C++ yang dibutuhkan PHP dan Python...", Color.FromArgb(37, 99, 235));
                RunPowerShellSetup("setup_vc_runtime.ps1", "");
                EnsureRuntimeDependencies();
                if (string.IsNullOrEmpty(phpBinary))
                {
                    this.Invoke((MethodInvoker)delegate
                    {
                        lblStatus.Text = "❌ PHP Runtime Tidak Ditemukan!";
                        lblStatus.ForeColor = Color.FromArgb(239, 68, 68);
                        lblUrl.Text = "Silakan letakkan folder 'php' portabel atau pasang XAMPP/Laragon.";
                        MessageBox.Show("PHP Runtime tidak ditemukan di komputer ini!\n\nUntuk menjadikannya 100% siap pakai tanpa instalasi, Anda cukup menyalin folder 'php' portabel ke dalam direktori aplikasi ini.", "PADU Launcher", MessageBoxButtons.OK, MessageBoxIcon.Warning);
                    });
                    return;
                }

                // 1. Prepare .env and key
                string envFile = Path.Combine(projectDir, ".env");
                string envExample = Path.Combine(projectDir, ".env.example");
                if (!File.Exists(envFile) && File.Exists(envExample))
                {
                    try { File.Copy(envExample, envFile); } catch {}
                }

                // Check APP_KEY
                try
                {
                    if (File.Exists(envFile))
                    {
                        string envContent = File.ReadAllText(envFile);
                        if (!envContent.Contains("APP_KEY=base64:"))
                        {
                            RunHiddenProcess(phpBinary, "artisan key:generate --force");
                        }
                    }
                }
                catch {}

                // Storage link & SQLite db
                string sqliteDb = Path.Combine(projectDir, "database", "database.sqlite");
                if (!File.Exists(sqliteDb))
                {
                    try { File.WriteAllText(sqliteDb, ""); } catch {}
                }

                // Device binding check on launcher startup: deteksi jika folder di-share ke laptop lain
                try
                {
                    string lockFile = Path.Combine(projectDir, "database", "device_lock.json");
                    string machineGuid = "";
                    try
                    {
                        object val = Microsoft.Win32.Registry.GetValue(@"HKEY_LOCAL_MACHINE\SOFTWARE\Microsoft\Cryptography", "MachineGuid", null);
                        if (val != null) machineGuid = val.ToString().Trim();
                    }
                    catch {}
                    string compName = Environment.MachineName != null ? Environment.MachineName.Trim().ToUpper() : "UNKNOWN";
                    string rawFp = (string.IsNullOrEmpty(machineGuid) ? "NO_GUID" : machineGuid) + "###" + compName;
                    
                    string currentFp = "";
                    using (var sha = System.Security.Cryptography.SHA256.Create())
                    {
                        byte[] bytes = sha.ComputeHash(System.Text.Encoding.UTF8.GetBytes(rawFp));
                        System.Text.StringBuilder sb = new System.Text.StringBuilder();
                        foreach (byte b in bytes) sb.Append(b.ToString("x2"));
                        currentFp = sb.ToString();
                    }

                    if (File.Exists(lockFile))
                    {
                        string content = File.ReadAllText(lockFile);
                        if (!content.Contains(currentFp))
                        {
                            // Laptop berbeda terdeteksi! Bersihkan dataset lama agar laptop baru mulai bersih
                            string duckFile = Path.Combine(projectDir, "database", "dataset.duckdb");
                            if (File.Exists(duckFile)) try { File.Delete(duckFile); } catch {}
                            string activeJson = Path.Combine(projectDir, "database", "active_dataset.json");
                            if (File.Exists(activeJson)) try { File.Delete(activeJson); } catch {}
                            string hashesJson = Path.Combine(projectDir, "database", "dataset_hashes.json");
                            if (File.Exists(hashesJson)) try { File.Delete(hashesJson); } catch {}
                        }
                    }
                }
                catch {}

                RunHiddenProcess(phpBinary, "artisan storage:link");
                RunHiddenProcess(phpBinary, "artisan migrate --force");
                RunHiddenProcess(phpBinary, "artisan db:seed --class=UserSeeder --force");

                // 2. Pick Port
                serverPort = GetAvailablePort(8000);
                string publicDir = Path.Combine(projectDir, "public");
                string serverPhp = Path.Combine(projectDir, "server.php");

                // 3. Launch PHP Built-in Server
                ProcessStartInfo psi = new ProcessStartInfo();
                psi.FileName = phpBinary;
                psi.Arguments = string.Format("-d variables_order=EGPCS -d memory_limit=1024M -d upload_max_filesize=500M -d post_max_size=550M -d max_execution_time=600 -d max_input_time=600 -t \"{0}\" -S 0.0.0.0:{1} \"{2}\"", publicDir, serverPort, serverPhp);
                psi.WorkingDirectory = projectDir;
                psi.CreateNoWindow = true;
                psi.UseShellExecute = false;
                psi.WindowStyle = ProcessWindowStyle.Hidden;

                try
                {
                    phpProcess = Process.Start(psi);
                }
                catch (Exception ex)
                {
                    this.Invoke((MethodInvoker)delegate
                    {
                        lblStatus.Text = "❌ Gagal Memulai Web Server";
                        lblStatus.ForeColor = Color.FromArgb(239, 68, 68);
                        lblUrl.Text = ex.Message;
                    });
                    return;
                }

                // 4. Wait for server to become responsive, then update UI and open browser
                string appUrl = "http://127.0.0.1:" + serverPort + "/";
                bool isReady = false;
                for (int i = 0; i < 120; i++)
                {
                    Thread.Sleep(500);
                    if (phpProcess == null || phpProcess.HasExited) break;
                    if (IsServerResponding(serverPort))
                    {
                        isReady = true;
                        break;
                    }
                }

                if (!isReady)
                {
                    SetStartupStatus("⚠️ Server belum merespons", "PHP tetap berjalan; coba buka browser lagi sebentar.", Color.FromArgb(245, 158, 11));
                    return;
                }

                this.Invoke((MethodInvoker)delegate
                {
                    lblStatus.Text = "🟢 Web Server PADU Berjalan Normal";
                    lblStatus.ForeColor = Color.FromArgb(34, 197, 94); // Emerald 500
                    lblUrl.Text = "Alamat: " + appUrl + (string.IsNullOrEmpty(updateNotice) ? "" : " | " + updateNotice);
                });

                OpenBrowser();
              }
              catch (Exception ex)
              {
                  try
                  {
                      string logDir = Path.Combine(projectDir, "storage", "logs");
                      Directory.CreateDirectory(logDir);
                      File.AppendAllText(Path.Combine(logDir, "launcher-startup.log"), DateTime.Now.ToString("s") + " " + ex + Environment.NewLine);
                  }
                  catch {}
                  SetStartupStatus("❌ Gagal memulai server", ex.Message, Color.FromArgb(239, 68, 68));
              }
            });

            serverThread.IsBackground = true;
            serverThread.Start();
        }

        private bool TryStartAutoUpdateHandoff()
        {
            string gitDir = Path.Combine(projectDir, ".git");
            if (!Directory.Exists(gitDir) && !File.Exists(gitDir)) return false;

            int exitCode;
            string error;
            RunCapturedProcess("git", "rev-parse --is-inside-work-tree", 10000, out error, out exitCode);
            if (exitCode != 0) return false;

            string upstream = RunCapturedProcess("git", "rev-parse --abbrev-ref --symbolic-full-name @{u}", 10000, out error, out exitCode).Trim();
            if (exitCode != 0 || string.IsNullOrEmpty(upstream))
            {
                updateNotice = "branch belum memiliki upstream Git";
                return false;
            }

            RunCapturedProcess("git", "fetch --quiet", 45000, out error, out exitCode);
            if (exitCode != 0)
            {
                updateNotice = "update belum dapat diperiksa; versi lokal tetap dijalankan";
                return false;
            }

            string counts = RunCapturedProcess("git", "rev-list --left-right --count HEAD...@{u}", 10000, out error, out exitCode).Trim();
            if (exitCode != 0) return false;
            string[] countParts = counts.Split(new char[] { '\t', ' ' }, StringSplitOptions.RemoveEmptyEntries);
            int ahead = 0;
            int behind = 0;
            if (countParts.Length > 1)
            {
                int.TryParse(countParts[0], out ahead);
                int.TryParse(countParts[1], out behind);
            }
            if (ahead > 0 && behind > 0)
            {
                updateNotice = "branch lokal berbeda dari GitHub; sinkronisasi otomatis dilewati";
                return false;
            }
            if (behind < 1)
            {
                updateNotice = "versi Git sudah terbaru";
                return false;
            }

            string localChanges = RunCapturedProcess("git", "status --porcelain --untracked-files=normal", 10000, out error, out exitCode);
            if (exitCode != 0 || !CanPreserveLocalChanges(localChanges))
            {
                updateNotice = "update tersedia, tetapi ditunda agar perubahan lokal tidak tertimpa";
                return false;
            }

            string updater = Path.Combine(projectDir, "padu-update-windows.ps1");
            if (!File.Exists(updater))
            {
                updateNotice = "update tersedia; launcher updater belum tersedia";
                return false;
            }

            string powershell = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.System), "WindowsPowerShell\\v1.0\\powershell.exe");
            if (!File.Exists(powershell)) powershell = "powershell.exe";
            string launcherPath = Process.GetCurrentProcess().MainModule.FileName;
            string arguments = "-NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File \"" + updater + "\" -ProjectDir \"" + projectDir + "\" -LauncherPath \"" + launcherPath + "\" -ParentPid " + Process.GetCurrentProcess().Id;

            try
            {
                ProcessStartInfo psi = new ProcessStartInfo(powershell, arguments);
                psi.WorkingDirectory = projectDir;
                psi.CreateNoWindow = true;
                psi.UseShellExecute = false;
                psi.WindowStyle = ProcessWindowStyle.Hidden;
                Process.Start(psi);
                updateHandoff = true;
                allowLauncherExit = true;
                BeginInvoke((MethodInvoker)delegate { Close(); });
                return true;
            }
            catch (Exception ex)
            {
                updateNotice = "update tersedia, tetapi launcher gagal memulai proses update";
                try
                {
                    string logDir = Path.Combine(projectDir, "storage", "logs");
                    Directory.CreateDirectory(logDir);
                    File.AppendAllText(Path.Combine(logDir, "launcher-startup.log"), DateTime.Now.ToString("s") + " Gagal memulai updater: " + ex.Message + Environment.NewLine);
                }
                catch {}
                return false;
            }
        }

        private bool CanPreserveLocalChanges(string statusOutput)
        {
            if (string.IsNullOrWhiteSpace(statusOutput)) return true;
            string[] protectedPaths = new string[] {
                "database/accounts_vault.json",
                "database/device_lock.json",
                "database/dataset_hashes.json",
                "storage/app/bast_metadata/active_rules.json",
                "storage/app/bast_metadata/learned_variables_log.json",
                "storage/app/bast_metadata/semantic_synonyms.json",
                "storage/app/bast_metadata/variable_registry.json"
            };

            string[] lines = statusOutput.Split(new char[] { '\r', '\n' }, StringSplitOptions.RemoveEmptyEntries);
            foreach (string line in lines)
            {
                if (line.Length < 4 || (line.Substring(0, 2) != " M" && line.Substring(0, 2) != " D")) return false;
                string path = line.Substring(3).Trim().Trim('"').Replace('\\', '/');
                bool knownLocalData = false;
                foreach (string protectedPath in protectedPaths)
                {
                    if (string.Equals(path, protectedPath, StringComparison.OrdinalIgnoreCase))
                    {
                        knownLocalData = true;
                        break;
                    }
                }
                if (!knownLocalData) return false;
            }
            return true;
        }

        private string RunCapturedProcess(string executable, string arguments, int timeoutMs, out string errorOutput, out int exitCode)
        {
            ProcessStartInfo psi = new ProcessStartInfo(executable, arguments);
            psi.WorkingDirectory = projectDir;
            psi.CreateNoWindow = true;
            psi.UseShellExecute = false;
            psi.RedirectStandardOutput = true;
            psi.RedirectStandardError = true;

            using (Process process = new Process())
            {
                process.StartInfo = psi;
                StringBuilder stdout = new StringBuilder();
                StringBuilder stderr = new StringBuilder();
                process.OutputDataReceived += (sender, eventArgs) => { if (eventArgs.Data != null) stdout.AppendLine(eventArgs.Data); };
                process.ErrorDataReceived += (sender, eventArgs) => { if (eventArgs.Data != null) stderr.AppendLine(eventArgs.Data); };
                process.Start();
                process.BeginOutputReadLine();
                process.BeginErrorReadLine();
                if (!process.WaitForExit(timeoutMs))
                {
                    try { process.Kill(); } catch {}
                    exitCode = -1;
                    errorOutput = "process timeout";
                    return "";
                }
                process.WaitForExit();
                exitCode = process.ExitCode;
                errorOutput = stderr.ToString();
                return stdout.ToString();
            }
        }

        private void SetStartupStatus(string status, string detail, Color color)
        {
            try
            {
                if (IsDisposed || !IsHandleCreated) return;
                BeginInvoke((MethodInvoker)delegate
                {
                    lblStatus.Text = status;
                    lblStatus.ForeColor = color;
                    lblUrl.Text = detail;
                });
            }
            catch {}
        }

        private void EnsureRuntimeDependencies()
        {
            if (string.IsNullOrEmpty(phpBinary) || !File.Exists(phpBinary))
            {
                SetStartupStatus("Memasang PHP", "Mengunduh runtime PHP portable...", Color.FromArgb(37, 99, 235));
                RunPowerShellSetup("setup_php.ps1", "");
                phpBinary = FindPhpBinary();
            }
            if (string.IsNullOrEmpty(phpBinary) || !File.Exists(phpBinary))
                throw new InvalidOperationException("PHP belum tersedia dan instalasi otomatis gagal. Periksa koneksi internet dan izin tulis folder aplikasi.");

            string phpCheck = "if(version_compare(PHP_VERSION, '8.2.0', '>=') && extension_loaded('ctype') && extension_loaded('dom') && extension_loaded('fileinfo') && extension_loaded('gd') && extension_loaded('iconv') && extension_loaded('libxml') && extension_loaded('mbstring') && extension_loaded('pdo_sqlite') && extension_loaded('simplexml') && extension_loaded('sqlite3') && extension_loaded('xml') && extension_loaded('xmlreader') && extension_loaded('xmlwriter') && extension_loaded('zip') && extension_loaded('zlib') && extension_loaded('openssl')) { exit(0); } exit(2);";
            if (RunProcess(phpBinary, "-r \"" + phpCheck + "\"", 30000) != 0)
            {
                SetStartupStatus("Memperbaiki PHP", "Menyiapkan PHP 8.2 portable dan ekstensi Laravel...", Color.FromArgb(37, 99, 235));
                RunPowerShellSetup("setup_php.ps1", "-InstallDir runtime\\php");
                string portablePhp = Path.Combine(projectDir, "runtime", "php", "php.exe");
                if (File.Exists(portablePhp) && RunProcess(portablePhp, "-r \"" + phpCheck + "\"", 30000) == 0) phpBinary = portablePhp;
                else throw new InvalidOperationException("PHP 8.2+ atau ekstensi wajib Laravel belum tersedia dan pemasangan PHP portable gagal.");
            }

            if (string.IsNullOrEmpty(pythonBinary) || !File.Exists(pythonBinary))
            {
                SetStartupStatus("Memasang Python", "Mengunduh Python portable...", Color.FromArgb(37, 99, 235));
                RunPowerShellSetup("setup_python.ps1", "-ForcePortable");
                pythonBinary = FindPythonBinary();
            }
            if (string.IsNullOrEmpty(pythonBinary) || !File.Exists(pythonBinary))
                throw new InvalidOperationException("Python belum tersedia dan instalasi otomatis gagal. Periksa koneksi internet dan izin tulis folder aplikasi.");

            string importCheck = "import sys; assert sys.version_info >= (3, 8); import duckdb, openpyxl";
            if (RunProcess(pythonBinary, "-c \"" + importCheck + "\"", 30000) != 0)
            {
                SetStartupStatus("Memasang modul analitik", "Menyiapkan DuckDB dan OpenPyXL...", Color.FromArgb(37, 99, 235));
                int installResult = RunProcess(pythonBinary, "-m pip install --disable-pip-version-check --quiet duckdb openpyxl", 600000);
                if (installResult != 0 || RunProcess(pythonBinary, "-c \"" + importCheck + "\"", 30000) != 0)
                {
                    RunPowerShellSetup("setup_python.ps1", "-ForcePortable");
                    string portablePython = Path.Combine(projectDir, "python", "python.exe");
                    if (!File.Exists(portablePython) || RunProcess(portablePython, "-c \"" + importCheck + "\"", 30000) != 0)
                    {
                        RunProcess(portablePython, "-m pip install --disable-pip-version-check --quiet duckdb openpyxl", 600000);
                        if (!File.Exists(portablePython) || RunProcess(portablePython, "-c \"" + importCheck + "\"", 30000) != 0)
                            throw new InvalidOperationException("Modul Python duckdb/openpyxl gagal dipasang otomatis. Periksa koneksi internet dan log launcher.");
                    }
                    pythonBinary = portablePython;
                }
            }
        }

        private void RunPowerShellSetup(string scriptName, string arguments)
        {
            string script = Path.Combine(projectDir, scriptName);
            if (!File.Exists(script)) throw new FileNotFoundException("Script installer runtime tidak ditemukan.", script);
            string powershell = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.System), "WindowsPowerShell\\v1.0\\powershell.exe");
            if (!File.Exists(powershell)) powershell = "powershell.exe";
            string args = "-NoProfile -ExecutionPolicy Bypass -File \"" + script + "\" " + arguments;
            int result = RunProcess(powershell, args, 900000);
            if (result != 0) throw new InvalidOperationException(scriptName + " gagal (exit code " + result + ").");
        }

        private int RunProcess(string executable, string arguments, int timeoutMs)
        {
            ProcessStartInfo psi = new ProcessStartInfo(executable, arguments);
            psi.WorkingDirectory = projectDir;
            psi.CreateNoWindow = true;
            psi.UseShellExecute = false;
            psi.RedirectStandardOutput = false;
            psi.RedirectStandardError = false;
            using (Process process = Process.Start(psi))
            {
                if (!process.WaitForExit(timeoutMs))
                {
                    try { process.Kill(); } catch {}
                    throw new TimeoutException(Path.GetFileName(executable) + " melebihi batas waktu instalasi.");
                }
                if (process.ExitCode != 0)
                {
                    string logDir = Path.Combine(projectDir, "storage", "logs");
                    Directory.CreateDirectory(logDir);
                    File.AppendAllText(Path.Combine(logDir, "launcher-startup.log"), DateTime.Now.ToString("s") + " " + executable + " " + arguments + " exited with code " + process.ExitCode + Environment.NewLine);
                }
                return process.ExitCode;
            }
        }

        private bool IsServerResponding(int port)
        {
            try
            {
                using (TcpClient client = new TcpClient())
                {
                    IAsyncResult result = client.BeginConnect("127.0.0.1", port, null, null);
                    bool success = result.AsyncWaitHandle.WaitOne(400);
                    if (!success) return false;
                    client.EndConnect(result);
                    return true;
                }
            }
            catch
            {
                return false;
            }
        }

        private void OpenBrowser()
        {
            try
            {
                string url = "http://127.0.0.1:" + serverPort + "/";
                Process.Start(new ProcessStartInfo(url) { UseShellExecute = true });
            }
            catch (Exception ex)
            {
                MessageBox.Show("Gagal membuka peramban: " + ex.Message);
            }
        }

        private void OpenFolder(string relPath)
        {
            try
            {
                string fullPath = Path.Combine(projectDir, relPath);
                if (!Directory.Exists(fullPath)) Directory.CreateDirectory(fullPath);
                Process.Start("explorer.exe", fullPath);
            }
            catch (Exception ex)
            {
                MessageBox.Show("Gagal membuka folder: " + ex.Message);
            }
        }

        private void ClearCache()
        {
            if (string.IsNullOrEmpty(phpBinary)) return;
            try
            {
                RunHiddenProcess(phpBinary, "artisan optimize:clear");
                MessageBox.Show("Cache sistem Laravel dan view template berhasil dibersihkan!", "PADU System", MessageBoxButtons.OK, MessageBoxIcon.Information);
            }
            catch (Exception ex)
            {
                MessageBox.Show("Gagal membersihkan cache: " + ex.Message);
            }
        }

        private void RunHiddenProcess(string exe, string args)
        {
            try
            {
                ProcessStartInfo psi = new ProcessStartInfo(exe, args);
                psi.WorkingDirectory = projectDir;
                psi.CreateNoWindow = true;
                psi.UseShellExecute = false;
                psi.WindowStyle = ProcessWindowStyle.Hidden;
                using (Process p = Process.Start(psi))
                {
                    p.WaitForExit(8000);
                }
            }
            catch {}
        }

        private void StopServer()
        {
            // 1. Finalisasi Sesi & Buat File Log Transaksi .txt di folder logs-transaksi/
            try
            {
                HttpWebRequest req = (HttpWebRequest)WebRequest.Create(string.Format("http://127.0.0.1:{0}/api/system/session-close", serverPort));
                req.Timeout = 1200;
                req.Method = "GET";
                using (HttpWebResponse res = (HttpWebResponse)req.GetResponse()) {}
            }
            catch
            {
                // Fallback jika web server sudah tidak merespon: buat file log dari buffer
                FallbackFinalizeSessionLog();
            }

            // 2. Bersihkan & Matikan Seluruh Sub-Process PHP & Python Tree
            if (phpProcess != null && !phpProcess.HasExited)
            {
                try
                {
                    ProcessStartInfo killTree = new ProcessStartInfo("taskkill", string.Format("/F /T /PID {0}", phpProcess.Id));
                    killTree.CreateNoWindow = true;
                    killTree.UseShellExecute = false;
                    killTree.WindowStyle = ProcessWindowStyle.Hidden;
                    using (Process kp = Process.Start(killTree)) { kp.WaitForExit(1000); }
                }
                catch {}

                try
                {
                    phpProcess.Kill();
                    phpProcess.WaitForExit(500);
                }
                catch {}
            }

            // Clean up any lingering process on the specific port
            try
            {
                ProcessStartInfo psi = new ProcessStartInfo("cmd.exe", string.Format("/c for /f \"tokens=5\" %%a in ('netstat -ano ^| findstr /C:\":{0} \" ^| findstr \"LISTENING\"') do taskkill /F /PID %%a", serverPort));
                psi.CreateNoWindow = true;
                psi.UseShellExecute = false;
                psi.WindowStyle = ProcessWindowStyle.Hidden;
                using (Process p = Process.Start(psi))
                {
                    p.WaitForExit(2000);
                }
            }
            catch {}

            // 3. Bersihkan sisa berkas scratch & cache residu
            try
            {
                string scratchDir = Path.Combine(projectDir, "scratch");
                if (Directory.Exists(scratchDir))
                {
                    string[] tmpFiles = Directory.GetFiles(scratchDir, "*.tmp");
                    foreach (string tf in tmpFiles) { try { File.Delete(tf); } catch {} }
                    string progFile = Path.Combine(scratchDir, "import_progress.json");
                    if (File.Exists(progFile)) { try { File.Delete(progFile); } catch {} }
                }
            }
            catch {}

            // Dataset disimpan persisten; menutup launcher tidak boleh menghapus data.
            // Bersihkan residu RAM sistem secara persisten (EmptyWorkingSet)
            try
            {
                EmptyWorkingSet(Process.GetCurrentProcess().Handle);
            }
            catch {}
        }

        private void FallbackFinalizeSessionLog()
        {
            try
            {
                string logsDir = Path.Combine(projectDir, "logs-transaksi");
                if (!Directory.Exists(logsDir)) Directory.CreateDirectory(logsDir);

                string activeFile = Path.Combine(logsDir, ".active_session.json");
                if (File.Exists(activeFile))
                {
                    string content = File.ReadAllText(activeFile);
                    string timestamp = DateTime.Now.ToString("yyyy-MM-dd_HHmmss");
                    string txtFile = Path.Combine(logsDir, string.Format("Log_Transaksi_{0}.txt", timestamp));

                    using (StreamWriter sw = new StreamWriter(txtFile, false, System.Text.Encoding.UTF8))
                    {
                        sw.WriteLine(new string('=', 82));
                        sw.WriteLine("             CATATAN LOG TRANSAKSI & AKTIVITAS HARIAN PENGGUNA");
                        sw.WriteLine("               PADU - PENGOLAH & ANALISIS DATA TERPADU (DTSEN)");
                        sw.WriteLine(new string('=', 82));
                        sw.WriteLine(string.Format("{0,-22}: {1}", "Waktu Sesi Ditutup", DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss")));
                        sw.WriteLine(string.Format("{0,-22}: Sesi selesai dan ditutup oleh pengguna.", "Keterangan"));
                        sw.WriteLine(new string('-', 82));
                        sw.WriteLine("DATA SESI TRANSAKSI:");
                        sw.WriteLine(content);
                        sw.WriteLine(new string('=', 82));
                        sw.WriteLine("SESI APLIKASI SELESAI & DITUTUP SECARA BERSIH");
                        sw.WriteLine("Status Pembersihan: Seluruh proses latar belakang dan residu RAM telah dibersihkan.");
                        sw.WriteLine(new string('=', 82));
                    }
                    try { File.Delete(activeFile); } catch {}
                }
            }
            catch {}
        }
    }
}
