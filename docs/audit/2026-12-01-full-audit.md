# Laporan Audit Menyeluruh Sistem HIP HRIS

- **Tanggal Audit**: 1 Desember 2026
- **Branch**: `dev` (`hris-api-main` & `hris-fe-main-v1`)
- **Lingkup Role**: `super-admin`, `admin`, `hr`, `finance`, `manager` (Kepala Toko), `security`, `employee` (termasuk karyawan `vendor`)
- **Metode Pengujian**: Black-box API E2E Matrix (7 role × 21 endpoint live), PHPUnit Feature Tests (89 test, 928 assertions), Audit Router/Guard Frontend, Audit UI Search & Filter, dan Pemeriksaan `storage/logs/laravel.log`

---

## a. Ringkasan Hasil Audit

| Kategori | Jumlah |
|---|---|
| Total Skenario Diuji | 34 |
| Berhasil (Lulus Langsung) | 25 |
| Gagal lalu Diperbaiki (Diperbaiki) | 9 |
| Menunggu Keputusan Bisnis | 0 |

- **Status Pengujian Otomatis Backend (`php artisan test`)**: 114 passed (1313 assertions), 0 failed.
- **Status Build Produksi Frontend (`npm run build`)**: Berhasil tanpa error.
- **Error HTTP 500 pada Matriks Live 7 Role × 21 Endpoint**: **0** (setelah perbaikan `AttendanceRepository` & `LeaveRequestRepository`).

---

## b. Tabel Black Box Testing per Modul

| No | Modul | Role | Skenario | Langkah | Hasil yang Diharapkan | Hasil Aktual | Status |
|---|---|---|---|---|---|---|---|
| 1 | Auth & MFA | `super-admin`, `admin`, `security` | Login dengan MFA wajib, TOTP valid/invalid, recovery code single-use, lockout 5× | `POST /api/v1/login`, `POST /api/v1/mfa/verify`, ulangi kode gagal 5× | Token terbit setelah TOTP/recovery valid; recovery code sekali pakai; lockout setelah 5 gagal | Berjalan sesuai ekspektasi (`MfaAuthenticationTest`) | Berhasil |
| 2 | Auth & Lifecycle | `employee` (resigned/deleted) | Login akun nonaktif/resigned ditolak dan token lama dicabut | Ubah status karyawan ke `resigned` atau hapus karyawan, coba akses endpoint dengan token lama lalu login ulang | Token lama `401`, login ulang ditolak (`403`/`422`), keluar otomatis dari team & project aktif | Berjalan sesuai ekspektasi (`DeletedEmployeeAuthBlockTest`, `EmployeeStatusAccountLifecycleTest`) | Berhasil |
| 3 | Locations & Teams | `super-admin`, `admin`, `hr` | Membuat Store baru → otomatis membuat 6 default team → akses Location Detail → tab Projects & Teams | `POST /api/v1/stores`, buka `LocationDetail.vue`, klik tab Teams & Projects | 6 default team otomatis dibuat; tab Teams & Projects menampilkan data lokasi terkait | Berjalan sesuai ekspektasi (`LocationTeamHierarchyTest`) | Berhasil |
| 4 | Locations & Teams | `manager` (Kepala Toko) | Mengakses lokasi milik sendiri vs lokasi lain | `GET /api/v1/stores/{own}`, `GET /api/v1/stores/{other}`, filter team/employee dengan `store_id` lain | Lokasi sendiri `200`, lokasi lain `403`, filter `store_id` lain tidak membocorkan data | Berjalan sesuai ekspektasi (`StoreHeadScopeTest`, `FilterValidationAndScopeTest`) | Berhasil |
| 5 | Employees | `admin`, `hr` | Create Employee lengkap (biodata, NPWP/PTKP, pendidikan, pengalaman kerja, keluarga, sertifikasi, bank, `work_location=event`) | `POST /api/v1/employees` → `GET /api/v1/employees/{id}` → `PUT /api/v1/employees/{id}` | Tersimpan lengkap, PTKP otomatis terhitung, `hybrid` ditolak `422` | Berjalan sesuai ekspektasi (`EmployeeBiodataSecurityTest`, `EmployeeWorkExperienceTest`, `EmployeeEducationEventBankTest`) | Berhasil |
| 6 | Employees | `hr`, `employee`, `manager` | Export PDF profil karyawan & tampilkan data sensitif (NIK/NPWP/BPJS) | `GET /api/v1/employees/{id}/export-pdf`, `GET /api/v1/employees/{id}?show_sensitive=1` | Data sensitif di-mask default, audit log `employee_exported` & `sensitive_data_viewed` tercatat, Kepala Toko diblokir untuk store lain | Berjalan sesuai ekspektasi (`EmployeeProfilePdfExportTest`, `EmployeeBiodataSecurityTest`) | Berhasil |
| 7 | Employees | `admin`, `hr` | Search & Filter kombinasi (Lokasi, Department, Employment Type, Work Location, Status, Vendor Name) | Pilih kombinasi filter di `EmployeeList.vue` & kirim nilai invalid ke `/api/v1/employees/all/paginated` | UI rapi tanpa icon bertabrakan/double chevron; nilai enum tidak valid mengembalikan `422` (bukan `500`) | Sebelumnya beberapa enum tidak divalidasi di controller & dropdown manual bertabrakan; telah distandarisasi dengan `SearchInput` + `FilterSelect` + validasi enum | Diperbaiki |
| 8 | Employees (Route Guard) | `security`, `finance`, `employee` | Akses langsung URL `/admin/employees`, `/admin/employees/:id`, `/admin/employees/:id/edit` | Buka URL langsung di browser | Ditolak route guard (`employee-list` / `employee-edit`) dan redirect ke dashboard | Sebelumnya `admin.employees`, `admin.employees.detail`, dan `admin.employees.edit` belum memiliki `meta.permission`; kini sudah dilindungi guard | Diperbaiki |
| 9 | Employees (API Access) | `employee` | Akses `GET /api/v1/employees/all/paginated` | Panggil API list employee sebagai role `employee` | Ditolak `403`; karyawan hanya mengakses `/my-profile` dan `/my-team*` | `employee-list` telah dicabut dari role `employee`; API mengembalikan `403`, sedangkan self-service tetap `200` (`RbacRevocationTest`) | Diperbaiki |
| 10 | Attendance | `super-admin` (tanpa employee profile) | Akses `GET /api/v1/my-attendances`, `GET /api/v1/my-attendance-statistics`, `GET /api/v1/last-attendance` | Panggil endpoint sebagai akun `super-admin` yang tidak memiliki baris `employee_profiles` | Mengembalikan array kosong / statistik 0 (`200`) atau `404` untuk last attendance, bukan `500` | Sebelumnya crash HTTP `500` (`Attempt to read property "id" on null`); sudah diperbaiki dengan null guard | Diperbaiki |
| 11 | Attendance | `employee` (internal & vendor) | Clock In/Out & My Attendance | `POST /api/v1/attendance/check-in`, `POST /api/v1/attendance/check-out`, `GET /api/v1/my-attendances` | Karyawan internal maupun vendor dapat clock in/out dan melihat riwayat presensi | Berjalan sesuai ekspektasi (`RetailStoresAndVendorSalesTest`) | Berhasil |
| 12 | Attendance | `admin`, `hr`, `manager` | Filter rekap Attendance berdasarkan `date`, `status`, dan `store_id` | `GET /api/v1/attendances/all/paginated?date=...&status=...&store_id=...` | Data terfilter akurat; nilai invalid mengembalikan `422`; Kepala Toko tidak bisa bypass ke store lain | Sebelumnya endpoint paginated hanya menerima `search`; kini mendukung `date`, `status`, `store_id` dengan validasi & scope | Diperbaiki |
| 13 | Leave Requests | `super-admin` (tanpa employee profile) | Akses `GET /api/v1/my-leave-requests` | Panggil endpoint sebagai `super-admin` tanpa `employee_profiles` | Mengembalikan array kosong (`200`), bukan `500` | Sebelumnya crash HTTP `500`; sudah diperbaiki dengan null guard | Diperbaiki |
| 14 | Leave Requests | `employee` (internal vs vendor), `hr`, `manager` | Ajukan cuti → Approve/Reject → Notifikasi; vendor ditolak | `POST /api/v1/leave-requests`, `POST /api/v1/leave-requests/approve/{id}` | Internal berhasil dan mengirim notifikasi; vendor ditolak `403`; filter `status`, `leave_type`, `store_id` tervalidasi | Berjalan sesuai ekspektasi (`RetailStoresAndVendorSalesTest`, `FilterValidationAndScopeTest`) | Berhasil |
| 15 | Payroll | `finance`, `admin` | Generate payroll periode cut-off 16–15 → Payroll Detail → Mark as Paid → Payslip karyawan; vendor dikecualikan | `POST /api/v1/payrolls/generate`, buka `PayrollDetail.vue`, filter jabatan, klik Mark as Paid | Perhitungan prorata & potongan absen akurat; vendor tidak masuk payroll; dropdown posisi dinamis | Dropdown posisi di `PayrollDetail.vue` sebelumnya hardcode (`Software Engineer`, dll.); sudah diganti `FilterSelect` dinamis | Diperbaiki |
| 16 | Payroll (Route Guard) | `hr`, `security`, `employee` | Akses langsung `/admin/payroll` dan `/admin/payroll/:id` | Buka URL langsung di browser & panggil `GET /api/v1/payrolls/all/paginated` | Ditolak guard frontend & API `403` | Sebelumnya route `admin.payroll.dashboard` & `admin.payroll.detail` belum memiliki `meta.permission`; sudah diperbaiki | Diperbaiki |
| 17 | Payroll (Scope Role) | `manager` (Kepala Toko) | Akses `GET /api/v1/payrolls/all/paginated` & `GET /api/v1/reports/payroll` | Panggil API payroll & buka sidebar sebagai `manager` | Ditolak `403` dan menu Payroll tidak tampil di sidebar; Payroll hanya untuk `super-admin`, `admin`, dan `finance` | Seluruh permission `payroll-*` telah dicabut dari `manager`, menu sidebar & tab payroll report disembunyikan, dan API mengembalikan `403` (`RbacRevocationTest`) | Diperbaiki |
| 18 | Projects & Events | `admin`, `manager` | Create project berbasis lokasi dengan checklist template → pilih PIC & members (`event` staff di atas) → Kanban task → status `completed` (read-only) | Buka `/admin/projects/create`, simpan, kelola task, ubah status ke `completed` | `store_id` wajib, PIC otomatis jadi member, checklist otomatis terbuat, status `completed` mengunci task untuk non-admin | Berjalan sesuai ekspektasi (`StoreEventProjectsTest`) | Berhasil |
| 19 | Projects (Routing) | `admin`, `manager`, `hr` | Navigasi `/admin/projects/create`, `/admin/projects/:id/edit`, redirect setelah create dari Location Detail | Klik "Add Project" di Location Detail, klik Edit pada card project, buka URL langsung sebagai HR | Route create/edit tidak bentrok dengan `:id`; HR diblokir pada create/edit; redirect kembali ke `admin.locations.detail` | Sebelumnya `/admin/projects/edit` salah path menjadi `/admin/projects/:id`, urutan `create` di bawah `:id`, `hr` masuk `roles`, dan redirect menunjuk `admin.stores.detail`; semua diperbaiki | Diperbaiki |
| 20 | Projects & Events | `hr`, `finance`, `employee` | Akses read-only HR/Finance, visibilitas budget, scope employee & update status task sendiri | `GET/POST/PUT/DELETE /api/v1/projects`, `PUT /api/v1/project-tasks/{id}` | HR & Finance read-only (`403` write); budget hanya tampil untuk `super-admin`/`admin`/`finance`/Kepala Toko pemilik; employee hanya update `status` task miliknya | Berjalan sesuai ekspektasi (`StoreEventProjectsTest`) | Berhasil |
| 21 | Brand Protection (CTI) | `super-admin`, `admin`, `security` | Scan typosquatting (`tld-swap`), urlscan.io, SSL/DNS, queue `scans`, proteksi scan macet | `POST /api/v1/cti/brand-scans`, `GET /api/v1/cti/brand-scans/latest`, `POST .../urlscan` | Scan terkirim ke queue `scans` dengan `--tld` & `tld-swap`; error DNS/429/401/timeout ditangani aman | Berjalan sesuai ekspektasi (`BrandScanQueueAndStaleTest`, `UrlscanBrandProtectionTest`) | Berhasil |
| 22 | Brand Protection (CTI) | `hr`, `finance`, `manager`, `employee` | Akses endpoint Brand Protection & Audit Log | `GET /api/v1/cti/brand-scans/latest`, `GET /api/v1/cti/audit-logs` | Ditolak `403` | Seluruh role non-CTI mendapat `403` | Berhasil |
| 23 | Email Breach (CTI) | Semua 7 role | Check-own vs Check-any email breach | `POST /api/v1/cti/breach-checks`, `POST /api/v1/cti/breach-checks/check-all` | Semua role bisa cek email sendiri; hanya `super-admin`, `admin`, `security` bisa cek email orang lain / semua | Berjalan sesuai ekspektasi (`SecurityRoleAndCtiAccessTest`) | Berhasil |
| 24 | Audit User (CTI) | `super-admin`, `admin`, `security` | Filter search, activity type (termasuk event baru), date range, dan detail modal | Buka `AuditUser.vue`, kombinasikan filter, kirim `activity_type` invalid | UI memakai `SearchInput` + `FilterSelect`, request lama dibatalkan (`AbortController`), nilai invalid ditolak `422` | Berjalan sesuai ekspektasi (`FilterValidationAndScopeTest`) | Berhasil |
| 25 | RBAC | `super-admin` vs 6 role lain | Kelola Role & Permission, proteksi role `super-admin`, Reset MFA | `GET /api/v1/roles`, `GET /api/v1/permissions/grouped`, `POST /api/v1/mfa/reset/{userId}` | Hanya `super-admin` mendapat `200` pada RBAC; 6 role lain termasuk `admin` mendapat `403`; role `super-admin` tidak bisa diubah/dihapus | Berjalan sesuai ekspektasi (`SuperAdminRoleAndSeederTest`) | Berhasil |
| 26 | Reports | `super-admin`, `admin`, `hr`, `finance`, `manager` vs `security`, `employee` | Overview, Attendance, Payroll, Employees report + Export CSV/PDF | `GET /api/v1/reports/overview`, pilih periode di `ReportsDashboard.vue` | Role berwenang mendapat `200` (manager ter-scope ke store miliknya); `security` & `employee` mendapat `403` | Berjalan sesuai ekspektasi (`ReportsSettingsNotificationsTest`) | Berhasil |
| 27 | Settings | Semua 7 role | Pengaturan Company, cut-off payroll, hari kerja per lokasi, notifikasi, ganti password | `GET /api/v1/settings`, `PUT /api/v1/settings/company`, `POST /api/v1/settings/change-password` | Personal settings dapat diakses semua role; Company settings dibatasi role berwenang (`403` untuk non-berwenang) | Berjalan sesuai ekspektasi (`ReportsSettingsNotificationsTest`) | Berhasil |
| 28 | Notifications & Profile | Semua 7 role | Notifikasi navbar, unread count, mark as read, My Profile | `GET /api/v1/notifications`, `GET /api/v1/my-profile` | Semua 7 role mendapat `200` untuk notifikasi & profil miliknya | Berjalan sesuai ekspektasi (Live 7-role matrix) | Berhasil |
| 29 | Global Search | Semua 7 role | Global search dengan query < 2 karakter vs valid | `GET /api/v1/search?q=a` dan query valid sesuai role | Query < 2 karakter ditolak `422`; hasil valid ter-scope sesuai role | Berjalan sesuai ekspektasi (`StoreHeadScopeTest`) | Berhasil |
| 30 | Upload Security | `super-admin`, `admin` | Upload `.svg`, `.php` menyamar `.jpg`, dan `shell.php` berisi PNG valid | `POST /api/v1/me`, `/employees`, `/teams`, `/projects` | File non-image/SVG ditolak `422`; ekstensi selalu diturunkan dari konten file (tidak pernah `.php`) | Berjalan sesuai ekspektasi (`ImageUploadSecurityTest`) | Berhasil |
| 31 | Telescope Security | Semua role | Akses `/telescope` di production vs local | Request `/telescope` saat `APP_ENV=production` | Mengembalikan `404` di non-local; gate `viewTelescope` hanya `super-admin` di `local` | Berjalan sesuai ekspektasi (`TelescopeSecurityTest`) | Berhasil |
| 32 | Error Handling | Semua role | Error 500 saat `APP_DEBUG=false` | Trigger exception di environment non-debug | Pesan generik tanpa membocorkan stacktrace/path internal | Berjalan sesuai ekspektasi (`ErrorHandlingDisclosureTest`) | Berhasil |
| 33 | Dashboard Upcoming Events | Semua role dengan `project-list` | Widget Upcoming Events 30 hari di Dashboard | Buka `Dashboard.vue` | Menampilkan jadwal event 30 hari ke depan sesuai scope akses user; tersembunyi untuk `security` | Berjalan sesuai ekspektasi | Berhasil |
| 34 | Search & Filter UI Responsiveness | Semua role | Desktop (1 baris grid) & Mobile (ditumpuk) di Employee, Project, Store, Team, Audit User, RBAC, Payroll Detail | Periksa layout komponen `SearchInput.vue` & `FilterSelect.vue` | Tidak ada icon bertabrakan dengan teks, tidak ada double chevron, tombol Reset Filters tampil saat >1 filter aktif | Berjalan sesuai ekspektasi (`npm run build` sukses) | Berhasil |

---

## c. Daftar Bug yang Ditemukan & Diperbaiki

| No | Lokasi | Penyebab | Perbaikan | Commit Hash |
|---|---|---|---|---|
| 1 | `hris-fe-main-v1`: `EmployeeList.vue`, `ProjectList.vue`, `StoreList.vue`, `TeamList.vue`, `AuditUser.vue`, `RoleList.vue`, `PermissionList.vue`, `PayrollDetail.vue`, `ReportsDashboard.vue`, `TaskBoard.vue` | Implementasi input search & `<select>` manual tidak seragam, icon bertabrakan dengan teks, chevron bawaan browser dobel, dropdown posisi di `PayrollDetail.vue` di-hardcode, dan request lama tidak dibatalkan saat mengetik cepat | Membuat komponen reusable `FilterSelect.vue` (`appearance-none` + chevron custom `pointer-events-none`), menerapkan `SearchInput.vue` & `FilterSelect.vue` di seluruh modul, menambah `AbortController` dan pembersihan parameter kosong di store, serta membuat opsi posisi `PayrollDetail.vue` dinamis | `41fee03` (`hris-fe-main-v1`) |
| 2 | `hris-api-main`: `EmployeeProfileController.php`, `AttendanceController.php`, `AttendanceRepository.php`, `LeaveRequestController.php`, `LeaveRequestRepository.php` | Validasi enum filter pada `employees/all/paginated` belum lengkap; endpoint paginated `attendances` dan `leave-requests` belum mendukung filter `date`, `status`, `leave_type`, dan `store_id` yang ter-scope | Menambahkan validasi enum ketat (`422` untuk nilai tidak valid), menambah dukungan filter `date`/`status`/`leave_type`/`store_id` dengan tetap menjaga scope Kepala Toko, dan menambahkan `FilterValidationAndScopeTest.php` | `d544e27` (`hris-api-main`) |
| 3 | `hris-api-main`: `AttendanceRepository.php` (`getMyAttendances`, `getMyAttendanceStatistics`, `getLastAttendanceByEmployee`) & `LeaveRequestRepository.php` (`getMyLeaveRequests`) | Mengakses `Auth::user()->employeeProfile->id` secara langsung tanpa null check menyebabkan HTTP `500` saat diakses oleh akun tanpa profil karyawan (mis. `super-admin`) | Menambahkan null guard pada `Auth::user()?->employeeProfile?->id` sehingga mengembalikan koleksi kosong / nilai 0 dengan aman | `a269de5` (`hris-api-main`) |
| 4 | `hris-fe-main-v1`: `src/router/project.js`, `src/router/team.js`, `src/router/payroll.js`, `src/router/employee.js`, `src/router/index.js`, `src/views/admin/project/ProjectCreate.vue` | Path `admin.projects.edit` bentrok dengan `admin.projects.detail` (`/admin/projects/:id`), route `create` diletakkan setelah `:id` di project & team, `hr` masih tercantum di `roles` create project, beberapa route sensitif (payroll, employee, team, project) belum memiliki `meta.permission`, dan redirect setelah create project dari Location Detail salah nama route (`admin.stores.detail`) | Memperbaiki path `admin.projects.edit` ke `/admin/projects/:id/edit`, memindahkan route `create` ke atas `:id`, menambahkan `meta.permission` di seluruh route sensitif, menghapus `hr` dari `roles` create/edit project, dan memperbaiki redirect ke `admin.locations.detail` | `717cecc` (`hris-fe-main-v1`) |

---

## d. Daftar Item "Menunggu Keputusan"

*Semua item telah diputuskan dan diselesaikan:*
1. **Akses Payroll untuk Role `manager` (Kepala Toko)** — **Selesai**: Seluruh permission `payroll-*` dicabut dari `manager` (Payroll khusus `super-admin`, `admin`, `finance`), menu Payroll di `Sidebar.vue` dan tab Payroll di `ReportsDashboard.vue` disembunyikan, serta endpoint `/api/v1/payrolls*` & `/api/v1/reports/payroll` mengembalikan `403`.
2. **Permission `employee-list` untuk Role `employee`** — **Selesai**: `employee-list` dicabut dari `employee` sehingga `/api/v1/employees*` mengembalikan `403` dan karyawan hanya mengakses `/my-profile`, `/my-team*`, serta endpoint self-service miliknya.
3. **Perapihan Hak Akses Role `manager` (Kepala Toko) ke Operasional Store** — **Selesai**: Permission `employee-create`, `employee-edit`, `employee-delete`, dan `employee-export` dicabut dari `manager` (data karyawan dikelola HR Head Office; `manager` hanya read-only karyawan store-nya dengan nilai sensitif tetap termasking). CRUD Projects/Events & Teams oleh `manager` ter-scope ke store yang dipimpin, dan penghapusan team yang masih memiliki anggota aktif ditolak (`422`).

---

## e. Matriks Hak Akses Akhir (Terverifikasi)

> **Pembaruan RBAC (12 Desember 2026)**: Role `admin` telah digabung ke `super-admin`. Role `admin` tetap ada di database untuk kompatibilitas historis, tetapi disembunyikan dari API/UI, tidak dapat di-assign (`422`), dan tidak lagi dimiliki user mana pun. MFA untuk `super-admin` bersifat opsional (dikeluarkan dari `MFA_ENFORCE_ROLES` default).

Legenda: **Penuh** = CRUD penuh, **Scope** = Terbatas pada store/project/data milik sendiri, **Read** = Hanya baca (GET), **Own** = Hanya milik sendiri, **–** = Tidak ada akses (`403` di API & tersembunyi di UI).

| Menu / Fitur | super-admin | hr | finance | manager | security | employee |
|---|---|---|---|---|---|---|
| Dashboard Statistics | Penuh | Penuh | Finance | Scope | Security | Own |
| Locations (Stores / HO) | Penuh | Penuh | Read | Scope (My Store) | – | – |
| Departments (Master Data) | Penuh | Penuh | – | – | – | – |
| Teams | Penuh | Penuh | Own (My Team) | Scope (CRUD, delete tanpa anggota aktif) + Own (My Team) | Own (My Team) | Own (My Team) |
| Employees | Penuh | Penuh | Read | Read (Scope, masked) | – | – |
| Export PDF Employee | Penuh | Penuh | Own (My Profile) | Own (My Profile) | Own (My Profile) | Own (My Profile) |
| Projects & Events | Penuh | Penuh (tanpa budget) | Read (dengan budget) | Scope (dengan budget) | – | Scope (tanpa budget) |
| Project Tasks | Penuh | Penuh | Read | Scope (terkunci jika selesai) | – | Own Status Only |
| Attendance (Admin Recap) | Penuh | Penuh | Read | Read (Scope) | – | – |
| Clock In/Out & My Attendance | Own* | Own | Own | Own | – | Own (internal & vendor) |
| Leave Requests (Approval) | Penuh | Penuh | Read | Scope | – | – |
| My Leave Requests | Own* | Own | Own | Own | Own | Own |
| Payroll Management | Penuh | – | Penuh | – | – | – |
| My Payslips | Own* | Own | Own | Own | Own | Own (non-vendor) |
| Reports: Rekap Gaji (Read-Only & Export) | Penuh | Read + Export | Read + Export | – | – | – |
| Reports (Non-Payroll) | Penuh | Penuh | Penuh | Scope | – | – |
| CTI: Brand Protection | Penuh | – | – | – | Penuh | – |
| CTI: Monitored Domains | Penuh | – | – | – | Penuh | – |
| CTI: Email Breach | Check-Any | Check-Own | Check-Own | Check-Own | Check-Any | Check-Own |
| CTI: Audit User Logs | Read + Export | – | – | – | Read + Export | – |
| CTI: Account Security (Lock/Unlock/Reset MFA) | Penuh (termasuk Super Admin lain) | – | – | – | Non-Super Admin | – |
| RBAC (Roles) | Penuh (`admin` disembunyikan) | – | – | – | – | – |
| Reset MFA User Lain | Penuh | – | – | – | Non-Super Admin | – |
| Settings (Company) | Penuh | Penuh | – | – | – | – |
| Settings (Personal, Password & MFA) | Own (MFA opsional) | Own | Own | Own | Own | Own |
| Notifications & My Profile | Own | Own | Own | Own | Own | Own |

> *Catatan `super-admin`*: jika akun `super-admin` tidak terhubung ke `EmployeeProfile`, menu self-service disembunyikan di sidebar dan endpoint self-service mengembalikan empty state / validasi `422` dengan aman (tanpa error `500`).
