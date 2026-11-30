import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import { Plus, Settings2 } from 'lucide-react';
import { useState, type FormEvent } from 'react';

interface ApprovalRouteRecord {
    id: number;
    module_key: string;
    department_id: number | null;
    route_name: string;
    tier_1_role: string;
    tier_2_role: string;
    tier_3_role: string | null;
    require_direct_manager: boolean;
    auto_escalate_hours: number | null;
    is_active: boolean;
    notes?: string | null;
    department?: { id: number; name: string } | null;
}

interface Props {
    routes: ApprovalRouteRecord[];
    departments: Array<{ id: number; name: string }>;
    moduleOptions: Array<{ value: string; label: string }>;
    roleOptions: string[];
}

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Pusat Persetujuan', href: '/workflow/approvals' },
    { title: 'Rute Persetujuan', href: '/workflow/routing' },
];

export default function WorkflowRouting({ routes, departments, moduleOptions, roleOptions }: Props) {
    const page = usePage<SharedData>();
    const flash = (page.props.flash ?? {}) as { success?: string; error?: string };

    const [moduleKey, setModuleKey] = useState(moduleOptions[0]?.value ?? 'ATTENDANCE_LEAVE');
    const [departmentId, setDepartmentId] = useState<string>('');
    const [routeName, setRouteName] = useState('Rute Persetujuan Kustom');
    const [tier1Role, setTier1Role] = useState('Manager');
    const [tier2Role, setTier2Role] = useState('HR Admin');
    const [tier3Role, setTier3Role] = useState('NONE');
    const [requireDirectManager, setRequireDirectManager] = useState(true);
    const [autoEscalateHours, setAutoEscalateHours] = useState('48');
    const [isActive, setIsActive] = useState(true);
    const [notes, setNotes] = useState('');

    const loadIntoEditor = (route: ApprovalRouteRecord): void => {
        setModuleKey(route.module_key);
        setDepartmentId(route.department_id ? String(route.department_id) : '');
        setRouteName(route.route_name);
        setTier1Role(route.tier_1_role);
        setTier2Role(route.tier_2_role);
        setTier3Role(route.tier_3_role ?? 'NONE');
        setRequireDirectManager(route.require_direct_manager);
        setAutoEscalateHours(String(route.auto_escalate_hours ?? 48));
        setIsActive(route.is_active);
        setNotes(route.notes ?? '');
    };

    const handleSave = (e: FormEvent): void => {
        e.preventDefault();
        router.post(
            '/workflow/routing',
            {
                module_key: moduleKey,
                department_id: departmentId ? Number(departmentId) : null,
                route_name: routeName,
                tier_1_role: tier1Role,
                tier_2_role: tier2Role,
                tier_3_role: tier3Role === 'NONE' ? null : tier3Role,
                require_direct_manager: requireDirectManager,
                auto_escalate_hours: Number(autoEscalateHours || 48),
                is_active: isActive,
                notes: notes || null,
            },
            { preserveScroll: true },
        );
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Pengaturan Rute Persetujuan" />

            <div className="mx-auto w-full max-w-6xl space-y-5 px-3 py-4 sm:px-6 sm:py-6">
                <div>
                    <h1 className="flex items-center gap-2 text-xl font-bold text-slate-900 sm:text-2xl">
                        <Settings2 className="h-6 w-6 text-slate-800" />
                        Pengaturan Rute Persetujuan Berjenjang
                    </h1>
                    <p className="text-xs text-slate-600 sm:text-sm">
                        Konfigurasi alur berjenjang untuk pengajuan Kehadiran/Cuti/Lembur, Klaim Biaya, dan Settlement per modul maupun per departemen.
                    </p>
                </div>

                {flash.success && (
                    <div className="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                        {flash.success}
                    </div>
                )}

                <div className="grid grid-cols-1 gap-5 lg:grid-cols-12">
                    <form onSubmit={handleSave} className="space-y-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs lg:col-span-5">
                        <div className="flex items-center gap-1.5 border-b border-slate-100 pb-2 text-sm font-bold text-slate-900">
                            <Plus className="h-4 w-4" />
                            Tambah / Perbarui Rute Persetujuan
                        </div>

                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-700">Modul Alur Kerja</label>
                            <select
                                value={moduleKey}
                                onChange={(e) => setModuleKey(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs"
                            >
                                {moduleOptions.map((opt) => (
                                    <option key={opt.value} value={opt.value}>
                                        {opt.label}
                                    </option>
                                ))}
                            </select>
                        </div>

                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-700">Departemen (Kosongkan untuk Global)</label>
                            <select
                                value={departmentId}
                                onChange={(e) => setDepartmentId(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs"
                            >
                                <option value="">Semua Departemen (Default Perusahaan)</option>
                                {departments.map((d) => (
                                    <option key={d.id} value={d.id}>
                                        {d.name}
                                    </option>
                                ))}
                            </select>
                        </div>

                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-700">Nama Rute</label>
                            <input
                                type="text"
                                required
                                value={routeName}
                                onChange={(e) => setRouteName(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs"
                            />
                        </div>

                        <div className="grid grid-cols-3 gap-2">
                            <div>
                                <label className="mb-1 block text-[11px] font-medium text-slate-700">Tingkat 1</label>
                                <select
                                    value={tier1Role}
                                    onChange={(e) => setTier1Role(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 bg-white px-2 py-1.5 text-xs"
                                >
                                    {roleOptions.map((r) => (
                                        <option key={r} value={r}>
                                            {r}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="mb-1 block text-[11px] font-medium text-slate-700">Tingkat 2</label>
                                <select
                                    value={tier2Role}
                                    onChange={(e) => setTier2Role(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 bg-white px-2 py-1.5 text-xs"
                                >
                                    {roleOptions.map((r) => (
                                        <option key={r} value={r}>
                                            {r}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="mb-1 block text-[11px] font-medium text-slate-700">Tingkat 3</label>
                                <select
                                    value={tier3Role}
                                    onChange={(e) => setTier3Role(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 bg-white px-2 py-1.5 text-xs"
                                >
                                    {roleOptions.map((r) => (
                                        <option key={r} value={r}>
                                            {r}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        </div>

                        <div className="grid grid-cols-2 gap-2 pt-1 text-xs">
                            <label className="flex items-center gap-2">
                                <input
                                    type="checkbox"
                                    checked={requireDirectManager}
                                    onChange={(e) => setRequireDirectManager(e.target.checked)}
                                />
                                Wajib Atasan Langsung
                            </label>
                            <label className="flex items-center gap-2">
                                <input type="checkbox" checked={isActive} onChange={(e) => setIsActive(e.target.checked)} />
                                Rute Aktif
                            </label>
                        </div>

                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-700">SLA Eskalasi (Jam)</label>
                            <input
                                type="number"
                                min="1"
                                max="720"
                                value={autoEscalateHours}
                                onChange={(e) => setAutoEscalateHours(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                            />
                        </div>

                        <textarea
                            rows={2}
                            value={notes}
                            onChange={(e) => setNotes(e.target.value)}
                            placeholder="Catatan aturan alur persetujuan..."
                            className="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs"
                        />

                        <button type="submit" className="w-full rounded-lg bg-slate-900 py-2 text-xs font-semibold text-white">
                            Simpan Rute Persetujuan
                        </button>
                    </form>

                    <div className="space-y-3 lg:col-span-7">
                        {routes.map((route) => (
                            <div key={route.id} className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                                <div className="flex flex-wrap items-start justify-between gap-2">
                                    <div>
                                        <div className="flex flex-wrap items-center gap-2 text-[11px]">
                                            <span className="rounded-md bg-slate-100 px-2 py-0.5 font-semibold text-slate-700">
                                                {route.module_key}
                                            </span>
                                            <span className="rounded-md bg-sky-50 px-2 py-0.5 font-semibold text-sky-700">
                                                {route.department?.name ?? 'Default Perusahaan'}
                                            </span>
                                            <span
                                                className={`rounded-full px-2 py-0.5 font-semibold ${
                                                    route.is_active ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-100 text-slate-600'
                                                }`}
                                            >
                                                {route.is_active ? 'Aktif' : 'Nonaktif'}
                                            </span>
                                        </div>
                                        <h3 className="mt-1 text-sm font-bold text-slate-900">{route.route_name}</h3>
                                        <p className="mt-0.5 text-xs text-slate-600">
                                            Alur: <strong>{route.tier_1_role}</strong> &rarr; <strong>{route.tier_2_role}</strong>
                                            {route.tier_3_role ? ` → ${route.tier_3_role}` : ''} · SLA {route.auto_escalate_hours ?? 48} jam
                                        </p>
                                        {route.notes && <p className="mt-1 text-[11px] text-slate-500">{route.notes}</p>}
                                    </div>
                                    <button
                                        type="button"
                                        onClick={() => loadIntoEditor(route)}
                                        className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-semibold text-slate-800"
                                    >
                                        Edit Rute
                                    </button>
                                </div>
                            </div>
                        ))}
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
