import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { CheckCircle2, Cpu, Fingerprint, Plus, RefreshCw, Server, Upload, Wifi, WifiOff } from 'lucide-react';
import { useState, type FormEvent } from 'react';

interface DeviceRecord {
    id: number;
    code: string;
    name: string;
    location: string;
    ip_address: string | null;
    port: number;
    comm_key: number;
    protocol: 'ZK_TCP' | 'ADMS_PUSH' | 'FILE_IMPORT' | string;
    connection_status: 'ONLINE' | 'OFFLINE' | 'MAINTENANCE' | string;
    last_synced_at: string | null;
    last_status: string | null;
    is_active: boolean;
    raw_logs_count: number;
}

interface RawLogRecord {
    id: number;
    fingerprint_pin: string;
    employee_code: string | null;
    employee_name: string | null;
    device_name: string;
    scanned_at: string | null;
    verify_mode: number;
    in_out_mode: number;
    is_processed: boolean;
}

interface Props {
    devices: DeviceRecord[];
    rawLogs: RawLogRecord[];
    stats: {
        total_devices: number;
        active_devices: number;
        raw_logs_total: number;
        unprocessed_logs: number;
        unmatched_pins: number;
    };
}

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Kehadiran & Sidik Jari', href: '/attendance/admin' },
    { title: 'Terminal Fingerprint', href: '/attendance/devices' },
];

export default function FingerprintDevicesIndex({ devices, rawLogs, stats }: Props) {
    const page = usePage<SharedData>();
    const flash = (page.props.flash ?? {}) as { success?: string; error?: string };

    const [editingId, setEditingId] = useState<number | null>(null);
    const [code, setCode] = useState('');
    const [name, setName] = useState('');
    const [location, setLocation] = useState('');
    const [ipAddress, setIpAddress] = useState('');
    const [port, setPort] = useState('4370');
    const [commKey, setCommKey] = useState('0');
    const [protocol, setProtocol] = useState('ZK_TCP');
    const [isActive, setIsActive] = useState(true);
    const [syncingId, setSyncingId] = useState<number | null>(null);

    // Log File Upload
    const [uploadDeviceId, setUploadDeviceId] = useState('');
    const [logFile, setLogFile] = useState<File | null>(null);
    const [uploading, setUploading] = useState(false);

    const resetForm = (): void => {
        setEditingId(null);
        setCode('');
        setName('');
        setLocation('');
        setIpAddress('');
        setPort('4370');
        setCommKey('0');
        setProtocol('ZK_TCP');
        setIsActive(true);
    };

    const loadDeviceForEdit = (d: DeviceRecord): void => {
        setEditingId(d.id);
        setCode(d.code);
        setName(d.name);
        setLocation(d.location);
        setIpAddress(d.ip_address ?? '');
        setPort(String(d.port ?? 4370));
        setCommKey(String(d.comm_key ?? 0));
        setProtocol(d.protocol ?? 'ZK_TCP');
        setIsActive(d.is_active);
    };

    const handleSaveDevice = (e: FormEvent): void => {
        e.preventDefault();
        router.post(
            '/attendance/devices',
            {
                id: editingId ?? undefined,
                code: code.trim() || undefined,
                name,
                location,
                ip_address: ipAddress.trim() || null,
                port: Number(port || 4370),
                comm_key: Number(commKey || 0),
                protocol,
                is_active: isActive,
            },
            {
                preserveScroll: true,
                onSuccess: () => resetForm(),
            },
        );
    };

    const handleSyncNow = (deviceId: number): void => {
        setSyncingId(deviceId);
        router.post(
            `/attendance/devices/${deviceId}/sync`,
            {},
            {
                preserveScroll: true,
                onFinish: () => setSyncingId(null),
            },
        );
    };

    const handleUploadLogFile = (e: FormEvent): void => {
        e.preventDefault();
        if (!logFile) return;

        setUploading(true);
        const formData = new FormData();
        formData.append('file', logFile);
        if (uploadDeviceId) {
            formData.append('device_id', uploadDeviceId);
        }

        router.post('/attendance/devices/upload-log', formData, {
            forceFormData: true,
            preserveScroll: true,
            onFinish: () => setUploading(false),
            onSuccess: () => setLogFile(null),
        });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Manajemen Terminal Fingerprint" />

            <div className="mx-auto w-full max-w-7xl space-y-5 px-3 py-4 sm:px-6 sm:py-6">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h1 className="flex items-center gap-2 text-xl font-bold text-slate-900 sm:text-2xl">
                            <Fingerprint className="h-6 w-6 text-slate-800" />
                            Manajemen Terminal Fingerprint &amp; Sync LAN
                        </h1>
                        <p className="text-xs text-slate-600 sm:text-sm">
                            Kelola mesin absensi ZKTeco/Solution/Fingerspot (TCP Port 4370), tarik log otomatis/manual, atau unggah cadangan file log mesin.
                        </p>
                    </div>
                    <Link
                        href="/attendance/admin"
                        className="w-fit rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700"
                    >
                        Buka Konsol Kehadiran
                    </Link>
                </div>

                {flash.success && (
                    <div className="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                        {flash.success}
                    </div>
                )}
                {flash.error && (
                    <div className="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800">
                        {flash.error}
                    </div>
                )}

                {/* Stats Summary */}
                <div className="grid grid-cols-2 gap-2.5 sm:grid-cols-5">
                    <div className="rounded-xl border border-slate-200 bg-white p-3">
                        <div className="text-[11px] text-slate-500">Total Terminal</div>
                        <div className="mt-1 text-lg font-bold">{stats.total_devices}</div>
                    </div>
                    <div className="rounded-xl border border-slate-200 bg-white p-3">
                        <div className="text-[11px] text-slate-500">Terminal Aktif</div>
                        <div className="mt-1 text-lg font-bold text-emerald-700">{stats.active_devices}</div>
                    </div>
                    <div className="rounded-xl border border-slate-200 bg-white p-3">
                        <div className="text-[11px] text-slate-500">Total Raw Log</div>
                        <div className="mt-1 text-lg font-bold">{stats.raw_logs_total}</div>
                    </div>
                    <div className="rounded-xl border border-slate-200 bg-white p-3">
                        <div className="text-[11px] text-slate-500">Belum Diproses</div>
                        <div className="mt-1 text-lg font-bold text-amber-700">{stats.unprocessed_logs}</div>
                    </div>
                    <div className="rounded-xl border border-slate-200 bg-white p-3">
                        <div className="text-[11px] text-slate-500">PIN Belum Cocok</div>
                        <div className="mt-1 text-lg font-bold text-rose-700">{stats.unmatched_pins}</div>
                    </div>
                </div>

                {/* Top Grid: Add/Edit Device Form + Fallback File Upload */}
                <div className="grid grid-cols-1 gap-5 lg:grid-cols-12">
                    <form onSubmit={handleSaveDevice} className="space-y-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs lg:col-span-7">
                        <div className="flex items-center justify-between border-b border-slate-100 pb-2">
                            <span className="flex items-center gap-1.5 text-sm font-bold text-slate-900">
                                <Plus className="h-4 w-4" />
                                {editingId ? 'Edit Konfigurasi Terminal' : 'Tambah Terminal Fingerprint Baru'}
                            </span>
                            {editingId && (
                                <button type="button" onClick={resetForm} className="text-xs font-medium text-slate-500 underline">
                                    Reset / Baru
                                </button>
                            )}
                        </div>

                        <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                            <div>
                                <label className="mb-1 block text-xs font-medium text-slate-700">Nama Terminal</label>
                                <input
                                    type="text"
                                    required
                                    value={name}
                                    onChange={(e) => setName(e.target.value)}
                                    placeholder="Contoh: Mesin Lobby Utama"
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                                />
                            </div>
                            <div>
                                <label className="mb-1 block text-xs font-medium text-slate-700">Lokasi Penempatan</label>
                                <input
                                    type="text"
                                    required
                                    value={location}
                                    onChange={(e) => setLocation(e.target.value)}
                                    placeholder="Contoh: Gedung A Lantai 1"
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                                />
                            </div>
                            <div>
                                <label className="mb-1 block text-xs font-medium text-slate-700">IP Address LAN</label>
                                <input
                                    type="text"
                                    value={ipAddress}
                                    onChange={(e) => setIpAddress(e.target.value)}
                                    placeholder="192.168.1.201"
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-mono"
                                />
                            </div>
                            <div className="grid grid-cols-2 gap-2">
                                <div>
                                    <label className="mb-1 block text-xs font-medium text-slate-700">Port TCP</label>
                                    <input
                                        type="number"
                                        min="1"
                                        max="65535"
                                        value={port}
                                        onChange={(e) => setPort(e.target.value)}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-mono"
                                    />
                                </div>
                                <div>
                                    <label className="mb-1 block text-xs font-medium text-slate-700">Comm Key</label>
                                    <input
                                        type="number"
                                        min="0"
                                        value={commKey}
                                        onChange={(e) => setCommKey(e.target.value)}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-mono"
                                    />
                                </div>
                            </div>
                            <div>
                                <label className="mb-1 block text-xs font-medium text-slate-700">Protokol Koneksi</label>
                                <select
                                    value={protocol}
                                    onChange={(e) => setProtocol(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs"
                                >
                                    <option value="ZK_TCP">ZK_TCP (Tarik LAN Otomatis Port 4370)</option>
                                    <option value="ADMS_PUSH">ADMS_PUSH (Push Server / iClock)</option>
                                    <option value="FILE_IMPORT">FILE_IMPORT (Upload File Manual)</option>
                                </select>
                            </div>
                            <div className="flex items-end pb-1.5">
                                <label className="flex items-center gap-2 text-xs font-medium text-slate-700">
                                    <input type="checkbox" checked={isActive} onChange={(e) => setIsActive(e.target.checked)} />
                                    Aktif untuk penarikan otomatis tiap 10 menit
                                </label>
                            </div>
                        </div>

                        <button type="submit" className="rounded-lg bg-slate-900 px-4 py-2 text-xs font-semibold text-white">
                            {editingId ? 'Perbarui Terminal' : 'Simpan Terminal Baru'}
                        </button>
                    </form>

                    {/* Fallback File Upload */}
                    <form onSubmit={handleUploadLogFile} className="space-y-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs lg:col-span-5">
                        <div className="flex items-center gap-1.5 border-b border-slate-100 pb-2 text-sm font-bold text-slate-900">
                            <Upload className="h-4 w-4 text-sky-600" />
                            Upload File Log Mesin (Cadangan Offline)
                        </div>
                        <p className="text-xs text-slate-600">
                            Unggah file ekspor langsung dari flashdisk mesin absen: <code>attlog.dat</code>, <code>.txt</code>, <code>.csv</code>, atau <code>.xlsx</code>.
                            Deduplikasi otomatis mencegah data ganda pada kombinasi <code>[fingerprint_pin, scanned_at]</code>.
                        </p>

                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-700">Asal Terminal (Opsional)</label>
                            <select
                                value={uploadDeviceId}
                                onChange={(e) => setUploadDeviceId(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs"
                            >
                                <option value="">-- Pilih Terminal Sumber --</option>
                                {devices.map((d) => (
                                    <option key={d.id} value={d.id}>
                                        {d.name} ({d.location})
                                    </option>
                                ))}
                            </select>
                        </div>

                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-700">Berkas Log (.dat / .csv / .xlsx)</label>
                            <input
                                type="file"
                                required
                                accept=".dat,.txt,.csv,.xlsx"
                                onChange={(e) => setLogFile(e.target.files?.[0] ?? null)}
                                className="block w-full text-xs text-slate-600"
                            />
                        </div>

                        <button
                            type="submit"
                            disabled={!logFile || uploading}
                            className="inline-flex w-full items-center justify-center gap-1.5 rounded-lg bg-sky-700 px-4 py-2 text-xs font-semibold text-white disabled:opacity-60"
                        >
                            <Upload className="h-3.5 w-3.5" />
                            {uploading ? 'Memproses Log...' : 'Upload File Log Mesin (.dat / .csv / .xlsx)'}
                        </button>
                    </form>
                </div>

                {/* Registered Devices Grid */}
                <div className="grid grid-cols-1 gap-3 md:grid-cols-2 lg:grid-cols-3">
                    {devices.map((d) => (
                        <div key={d.id} className="flex flex-col justify-between gap-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                            <div className="space-y-1.5">
                                <div className="flex items-start justify-between gap-2">
                                    <div>
                                        <span className="font-mono text-[11px] font-semibold text-slate-500">{d.code}</span>
                                        <h3 className="text-sm font-bold text-slate-900">{d.name}</h3>
                                        <p className="text-xs text-slate-600">{d.location}</p>
                                    </div>
                                    <span
                                        className={`inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-semibold ${
                                            d.connection_status === 'ONLINE'
                                                ? 'bg-emerald-100 text-emerald-800'
                                                : 'bg-rose-100 text-rose-800'
                                        }`}
                                    >
                                        {d.connection_status === 'ONLINE' ? <Wifi className="h-3 w-3" /> : <WifiOff className="h-3 w-3" />}
                                        {d.connection_status}
                                    </span>
                                </div>

                                <div className="rounded-lg bg-slate-50 p-2 text-[11px] font-mono text-slate-700 space-y-0.5">
                                    <div className="flex items-center gap-1.5">
                                        <Server className="h-3.5 w-3.5 text-slate-500" />
                                        {d.ip_address ?? 'Manual/Offline'}:{d.port} · Key: {d.comm_key}
                                    </div>
                                    <div className="flex items-center gap-1.5">
                                        <Cpu className="h-3.5 w-3.5 text-slate-500" />
                                        Protokol: {d.protocol} · Raw Logs: {d.raw_logs_count}
                                    </div>
                                </div>

                                {d.last_synced_at && (
                                    <p className="text-[11px] text-slate-500">Sync Terakhir: {d.last_synced_at}</p>
                                )}
                                {d.last_status && (
                                    <p className="line-clamp-2 text-[11px] text-slate-600">{d.last_status}</p>
                                )}
                            </div>

                            <div className="flex items-center gap-2 pt-1">
                                <button
                                    type="button"
                                    onClick={() => handleSyncNow(d.id)}
                                    disabled={!d.is_active || syncingId === d.id}
                                    className="inline-flex flex-1 items-center justify-center gap-1.5 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white disabled:opacity-50"
                                >
                                    <RefreshCw className={`h-3.5 w-3.5 ${syncingId === d.id ? 'animate-spin' : ''}`} />
                                    {syncingId === d.id ? 'Menarik...' : 'Tarik Data Sekarang (Sync Now)'}
                                </button>
                                <button
                                    type="button"
                                    onClick={() => loadDeviceForEdit(d)}
                                    className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-semibold text-slate-700"
                                >
                                    Edit
                                </button>
                            </div>
                        </div>
                    ))}
                </div>

                {/* Recent Raw Logs Table */}
                <div className="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xs">
                    <div className="border-b border-slate-200 bg-slate-50 px-4 py-3 text-xs font-bold uppercase text-slate-700">
                        Log Mentah Fingerprint Terbaru (`attendance_raw_logs`)
                    </div>
                    <div className="overflow-x-auto">
                        <table className="w-full text-left text-xs">
                            <thead className="border-b bg-slate-50/70 text-[11px] uppercase text-slate-500">
                                <tr>
                                    <th className="px-4 py-2.5">PIN Mesin</th>
                                    <th className="px-4 py-2.5">Karyawan</th>
                                    <th className="px-4 py-2.5">Waktu Scan</th>
                                    <th className="px-4 py-2.5">Terminal</th>
                                    <th className="px-4 py-2.5">Mode</th>
                                    <th className="px-4 py-2.5">Status Proses</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {rawLogs.length === 0 ? (
                                    <tr>
                                        <td colSpan={6} className="px-4 py-6 text-center text-slate-500">
                                            Belum ada raw log sidik jari tercatat.
                                        </td>
                                    </tr>
                                ) : (
                                    rawLogs.map((log) => (
                                        <tr key={log.id} className="hover:bg-slate-50/50">
                                            <td className="px-4 py-2.5 font-mono font-semibold">{log.fingerprint_pin}</td>
                                            <td className="px-4 py-2.5">
                                                {log.employee_name ? (
                                                    <span>
                                                        {log.employee_name} <span className="font-mono text-slate-500">({log.employee_code})</span>
                                                    </span>
                                                ) : (
                                                    <span className="font-medium text-rose-600">PIN belum ditautkan ke karyawan</span>
                                                )}
                                            </td>
                                            <td className="px-4 py-2.5 font-mono">{log.scanned_at}</td>
                                            <td className="px-4 py-2.5">{log.device_name}</td>
                                            <td className="px-4 py-2.5 font-mono">
                                                InOut: {log.in_out_mode} / Verify: {log.verify_mode}
                                            </td>
                                            <td className="px-4 py-2.5">
                                                {log.is_processed ? (
                                                    <span className="inline-flex items-center gap-1 rounded-full bg-emerald-100 px-2 py-0.5 text-[11px] font-semibold text-emerald-800">
                                                        <CheckCircle2 className="h-3 w-3" />
                                                        Diproses
                                                    </span>
                                                ) : (
                                                    <span className="rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-semibold text-amber-800">
                                                        Menunggu / Unmatched
                                                    </span>
                                                )}
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
