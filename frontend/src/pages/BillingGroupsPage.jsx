import { Alert, Button, Card, DatePicker, Descriptions, Drawer, Empty, Form, Input, Modal, Select, Space, Statistic, Switch, Table, Tabs, Tag, message } from 'antd';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import dayjs from 'dayjs';
import { PlusOutlined, ReloadOutlined, TeamOutlined } from '@ant-design/icons';
import Can from '../components/common/Can.jsx';
import PageHeader from '../components/common/PageHeader.jsx';
import ResponsiveTable from '../components/tables/ResponsiveTable.jsx';
import StatusBadge from '../components/common/StatusBadge.jsx';
import MoneyInput from '../components/common/MoneyInput.jsx';
import { api } from '../services/estateApi.js';
import { useDebounce } from '../hooks/useDebounce.js';
import { formatCurrency, formatDate, formatDateTime } from '../utils/format.js';
import { getApiErrorMessage, mapValidationErrors } from '../utils/apiError.js';

const nextPeriodStart = () => dayjs().add(1, 'month').startOf('month');

export default function BillingGroupsPage() {
  const queryClient = useQueryClient();
  const [filters, setFilters] = useState({ search: '', status: undefined, page: 1, per_page: 15 });
  const [groupModal, setGroupModal] = useState({ mode: null, record: null });
  const [rateGroup, setRateGroup] = useState(null);
  const [detailGroup, setDetailGroup] = useState(null);
  const [memberModal, setMemberModal] = useState(false);
  const [transferTarget, setTransferTarget] = useState(null);
  const [removalTarget, setRemovalTarget] = useState(null);
  const [unitSearch, setUnitSearch] = useState('');
  const [unitClusterId, setUnitClusterId] = useState(undefined);
  const [unitBlock, setUnitBlock] = useState('');
  const [unitPage, setUnitPage] = useState(1);
  const [selectedUnitIds, setSelectedUnitIds] = useState([]);
  const [effectiveFrom, setEffectiveFrom] = useState(nextPeriodStart());
  const [effectiveUntil, setEffectiveUntil] = useState(dayjs().endOf('month'));
  const debouncedSearch = useDebounce(filters.search);
  const debouncedUnitSearch = useDebounce(unitSearch);
  const [groupForm] = Form.useForm();
  const [rateForm] = Form.useForm();
  const [transferForm] = Form.useForm();
  const [removalForm] = Form.useForm();

  const params = { ...filters, search: debouncedSearch || undefined, status: filters.status === undefined ? undefined : filters.status ? 'active' : 'inactive' };
  const groups = useQuery({ queryKey: ['billing-groups', params], queryFn: () => api.billingGroups.list(params) });
  const summary = useQuery({ queryKey: ['billing-groups-summary'], queryFn: api.billingGroups.summary });
  const groupOptions = useQuery({ queryKey: ['billing-groups', 'active-options'], queryFn: () => api.billingGroups.list({ status: 'active', per_page: 100 }) });
  const clusters = useQuery({ queryKey: ['clusters'], queryFn: () => api.clusters.list() });
  const detail = useQuery({ queryKey: ['billing-groups', detailGroup?.id], queryFn: () => api.billingGroups.detail(detailGroup.id), enabled: Boolean(detailGroup) });
  const members = useQuery({ queryKey: ['billing-groups', detailGroup?.id, 'units'], queryFn: () => api.billingGroups.members(detailGroup.id, { per_page: 20 }), enabled: Boolean(detailGroup) });
  const rateHistories = useQuery({ queryKey: ['billing-groups', detailGroup?.id, 'rates'], queryFn: () => api.billingGroups.rateHistories(detailGroup.id), enabled: Boolean(detailGroup) });
  const activities = useQuery({ queryKey: ['billing-groups', detailGroup?.id, 'activities'], queryFn: () => api.billingGroups.activities(detailGroup.id), enabled: Boolean(detailGroup) });
  const availableUnits = useQuery({
    queryKey: ['billing-groups', 'available-units', detailGroup?.id, debouncedUnitSearch, unitClusterId, unitBlock, unitPage, effectiveFrom.format('YYYY-MM-DD')],
    queryFn: () => api.billingGroups.availableUnits({ search: debouncedUnitSearch || undefined, cluster_id: unitClusterId, block: unitBlock || undefined, effective_from: effectiveFrom.format('YYYY-MM-DD'), page: unitPage, per_page: 10 }),
    enabled: memberModal && Boolean(detailGroup),
  });

  function refreshGroups() {
    queryClient.invalidateQueries({ queryKey: ['billing-groups'] });
    queryClient.invalidateQueries({ queryKey: ['billing-groups-summary'] });
  }

  function handleError(error, form) {
    if (form) form.setFields(mapValidationErrors(error));
    message.error(getApiErrorMessage(error));
  }

  const createGroup = useMutation({
    mutationFn: (values) => api.billingGroups.create({ ...values, rate_effective_from: values.rate_effective_from.format('YYYY-MM-DD'), rate_reason: values.rate_reason || 'Tarif awal saat grup dibuat.' }),
    onSuccess: () => { message.success('Billing Group berhasil dibuat'); setGroupModal({ mode: null, record: null }); refreshGroups(); },
    onError: (error) => handleError(error, groupForm),
  });
  const updateGroup = useMutation({
    mutationFn: (values) => api.billingGroups.update(groupModal.record.id, values),
    onSuccess: () => { message.success('Billing Group diperbarui'); setGroupModal({ mode: null, record: null }); refreshGroups(); },
    onError: (error) => handleError(error, groupForm),
  });
  const deactivateGroup = useMutation({
    mutationFn: (group) => group.is_active ? api.billingGroups.deactivate(group.id) : api.billingGroups.update(group.id, { is_active: true }),
    onSuccess: () => { message.success('Status Billing Group diperbarui'); refreshGroups(); },
    onError: (error) => handleError(error),
  });
  const changeRate = useMutation({
    mutationFn: (values) => api.billingGroups.changeRate(rateGroup.id, { monthly_fee: Number(values.monthly_fee), effective_from: values.effective_from.format('YYYY-MM-DD'), reason: values.reason }),
    onSuccess: () => { message.success('Tarif baru dijadwalkan untuk tagihan mendatang'); setRateGroup(null); rateForm.resetFields(); refreshGroups(); queryClient.invalidateQueries({ queryKey: ['billing-groups', detailGroup?.id] }); queryClient.invalidateQueries({ queryKey: ['billing-groups', detailGroup?.id, 'rates'] }); },
    onError: (error) => handleError(error, rateForm),
  });
  const assignUnits = useMutation({
    mutationFn: () => api.billingGroups.assignUnits(detailGroup.id, { unit_ids: selectedUnitIds, effective_from: effectiveFrom.format('YYYY-MM-DD') }),
    onSuccess: () => { message.success('Unit berhasil ditambahkan'); setMemberModal(false); setSelectedUnitIds([]); refreshGroups(); queryClient.invalidateQueries({ queryKey: ['billing-groups', detailGroup.id, 'units'] }); },
    onError: (error) => handleError(error),
  });
  const removeUnit = useMutation({
    mutationFn: () => api.billingGroups.removeUnit(detailGroup.id, removalTarget.unit_id, { effective_until: effectiveUntil.format('YYYY-MM-DD') }),
    onSuccess: () => { message.success('Keanggotaan unit diakhiri'); setRemovalTarget(null); queryClient.invalidateQueries({ queryKey: ['billing-groups', detailGroup.id, 'units'] }); refreshGroups(); },
    onError: (error) => handleError(error, removalForm),
  });
  const transferUnits = useMutation({
    mutationFn: (values) => api.billingGroups.transferUnits(detailGroup.id, { to_billing_group_id: values.to_billing_group_id, unit_ids: [transferTarget.unit_id], effective_from: values.effective_from.format('YYYY-MM-DD') }),
    onSuccess: () => { message.success('Unit berhasil dipindahkan'); setTransferTarget(null); queryClient.invalidateQueries({ queryKey: ['billing-groups', detailGroup.id, 'units'] }); refreshGroups(); },
    onError: (error) => handleError(error, transferForm),
  });

  function openCreate() {
    groupForm.resetFields();
    groupForm.setFieldsValue({ is_active: true, rate_effective_from: nextPeriodStart() });
    setGroupModal({ mode: 'create', record: null });
  }

  function openEdit(group) {
    groupForm.setFieldsValue({ code: group.code, name: group.name, description: group.description, is_active: group.is_active });
    setGroupModal({ mode: 'edit', record: group });
  }

  function openRate(group) {
    rateForm.setFieldsValue({ current_fee: formatCurrency(group.effective_monthly_fee ?? group.monthly_fee), monthly_fee: Number(group.effective_monthly_fee ?? group.monthly_fee), effective_from: nextPeriodStart() });
    setRateGroup(group);
  }

  function openMembers(group) {
    setDetailGroup(group);
    setMemberModal(true);
    setSelectedUnitIds([]);
    setUnitPage(1);
    setUnitSearch('');
    setUnitClusterId(undefined);
    setUnitBlock('');
    setEffectiveFrom(nextPeriodStart());
  }

  const columns = [
    { title: 'Kode', dataIndex: 'code', width: 130 },
    { title: 'Nama Billing Group', dataIndex: 'name', width: 220 },
    { title: 'Tarif Bulanan', dataIndex: 'effective_monthly_fee', width: 150, render: formatCurrency },
    { title: 'Jumlah Unit', dataIndex: 'active_members_count', width: 110, align: 'right' },
    { title: 'Total Bulanan', dataIndex: 'active_monthly_total', width: 150, render: formatCurrency },
    { title: 'Status', dataIndex: 'is_active', width: 100, render: (value) => <StatusBadge type="active" value={value} /> },
    { title: 'Dibuat', dataIndex: 'created_at', width: 120, render: formatDate },
    { title: 'Aksi', fixed: 'right', width: 260, render: (_, group) => (
      <Space wrap size={4}>
        <Button size="small" onClick={() => setDetailGroup(group)}>Detail</Button>
        <Can permission="billing-groups.manage-members"><Button size="small" icon={<TeamOutlined />} onClick={() => openMembers(group)}>Anggota</Button></Can>
        <Can permission="billing-groups.update"><Button size="small" onClick={() => openEdit(group)}>Edit</Button></Can>
        <Can permission="billing-groups.change-rate"><Button size="small" onClick={() => openRate(group)}>Tarif</Button></Can>
        {group.is_active ? <Can permission="billing-groups.delete"><Button size="small" danger onClick={() => Modal.confirm({ title: 'Nonaktifkan Billing Group?', content: group.name, okText: 'Nonaktifkan', okButtonProps: { danger: true }, onOk: () => deactivateGroup.mutate(group) })}>Nonaktifkan</Button></Can> : <Can permission="billing-groups.update"><Button size="small" onClick={() => deactivateGroup.mutate(group)}>Aktifkan</Button></Can>}
      </Space>
    ) },
  ];

  const memberColumns = [
    { title: 'Cluster', dataIndex: ['unit', 'cluster', 'name'] },
    { title: 'Blok', dataIndex: ['unit', 'block'], width: 90 },
    { title: 'Unit', dataIndex: 'unit_id', width: 110 },
    { title: 'Pemilik/Penghuni', render: (_, row) => row.unit?.tenant_resident?.name || row.unit?.resident?.name || '-' },
    { title: 'Mulai', dataIndex: 'effective_from', render: formatDate },
    { title: 'Berakhir', dataIndex: 'effective_until', render: (value) => value ? formatDate(value) : 'Aktif' },
    { title: 'Aksi', width: 170, render: (_, row) => row.effective_until ? <Tag>Riwayat</Tag> : <Space>
      <Can permission="billing-groups.manage-members"><Button size="small" onClick={() => { transferForm.resetFields(); transferForm.setFieldsValue({ effective_from: dayjs(row.effective_from).add(1, 'month').startOf('month') }); setTransferTarget(row); }}>Pindah</Button></Can>
      <Can permission="billing-groups.manage-members"><Button size="small" danger onClick={() => { removalForm.resetFields(); const start = dayjs(row.effective_from); setEffectiveUntil((start.isAfter(dayjs()) ? start : dayjs()).endOf('month')); setRemovalTarget(row); }}>Keluarkan</Button></Can>
    </Space> },
  ];

  return (
    <section>
      <PageHeader
        title="Billing Groups"
        subtitle="Kelola tarif IPL khusus untuk unit lintas cluster. Perubahan hanya berlaku untuk tagihan yang dibuat setelah tanggal efektif."
        breadcrumbs={[{ label: 'Billing Groups' }]}
        onRefresh={() => { groups.refetch(); summary.refetch(); }}
        loading={groups.isFetching || summary.isFetching}
        extra={<Can permission="billing-groups.create"><Button type="primary" icon={<PlusOutlined />} onClick={openCreate}>Tambah Grup</Button></Can>}
      />
      <div className="stats-grid">
        <Card><Statistic title="Total Billing Groups" value={summary.data?.data?.total_groups ?? 0} /></Card>
        <Card><Statistic title="Grup Aktif" value={summary.data?.data?.active_groups ?? 0} /></Card>
        <Card><Statistic title="Unit dalam Grup" value={summary.data?.data?.units_in_groups ?? 0} /></Card>
        <Card><Statistic title="Total Tarif Bulanan" value={summary.data?.data?.monthly_total ?? 0} formatter={(value) => formatCurrency(value)} /></Card>
      </div>
      <Card>
        <Space wrap style={{ marginBottom: 16 }}>
          <Input.Search allowClear placeholder="Cari kode atau nama grup" value={filters.search} onChange={(event) => setFilters({ ...filters, search: event.target.value, page: 1 })} style={{ width: 280 }} />
          <Select allowClear placeholder="Semua status" value={filters.status} onChange={(value) => setFilters({ ...filters, status: value, page: 1 })} options={[{ value: true, label: 'Aktif' }, { value: false, label: 'Nonaktif' }]} style={{ width: 150 }} />
          <Button icon={<ReloadOutlined />} onClick={() => refreshGroups()}>Muat ulang</Button>
        </Space>
        <ResponsiveTable
          query={groups}
          data={groups.data?.data || []}
          meta={groups.data?.meta}
          onChange={(pagination) => setFilters({ ...filters, page: pagination.current, per_page: pagination.pageSize })}
          columns={columns}
          scrollX={1250}
          pagination={{ current: filters.page, pageSize: filters.per_page, total: groups.data?.meta?.total || 0, showSizeChanger: true }}
        />
      </Card>

      <Modal title={groupModal.mode === 'edit' ? 'Edit Billing Group' : 'Tambah Billing Group'} open={Boolean(groupModal.mode)} onCancel={() => setGroupModal({ mode: null, record: null })} onOk={() => groupForm.submit()} confirmLoading={createGroup.isPending || updateGroup.isPending} destroyOnHidden>
        <Form form={groupForm} layout="vertical" onFinish={(values) => groupModal.mode === 'edit' ? updateGroup.mutate(values) : createGroup.mutate(values)}>
          <Form.Item label="Kode Grup" name="code" rules={[{ required: true }, { max: 30 }]}><Input disabled={groupModal.mode === 'edit'} /></Form.Item>
          <Form.Item label="Nama Grup" name="name" rules={[{ required: true }, { max: 120 }]}><Input /></Form.Item>
          {groupModal.mode === 'create' ? <>
            <Form.Item label="Tarif IPL Bulanan" name="monthly_fee" rules={[{ required: true }]}><MoneyInput /></Form.Item>
            <Form.Item label="Berlaku Mulai" name="rate_effective_from" rules={[{ required: true }]}><DatePicker picker="month" style={{ width: '100%' }} disabledDate={(date) => date.isBefore(dayjs().startOf('month'), 'month')} /></Form.Item>
            <Form.Item label="Alasan Tarif Awal" name="rate_reason"><Input /></Form.Item>
          </> : null}
          <Form.Item label="Deskripsi" name="description"><Input.TextArea rows={3} /></Form.Item>
          {groupModal.mode === 'edit' ? <Form.Item label="Status Aktif" name="is_active" valuePropName="checked"><Switch /></Form.Item> : null}
        </Form>
      </Modal>

      <Modal title={`Ubah Tarif: ${rateGroup?.name || ''}`} open={Boolean(rateGroup)} onCancel={() => setRateGroup(null)} onOk={() => Modal.confirm({ title: 'Jadwalkan perubahan tarif?', content: 'Tarif hanya berlaku untuk tagihan baru pada periode efektif. Tagihan yang sudah dibuat tidak berubah.', onOk: () => rateForm.submit() })} confirmLoading={changeRate.isPending} destroyOnHidden>
        <Alert type="info" showIcon message="Tagihan yang sudah dibuat tidak akan berubah." style={{ marginBottom: 16 }} />
        <Form form={rateForm} layout="vertical" onFinish={(values) => changeRate.mutate(values)}>
          <Form.Item label="Tarif Saat Ini" name="current_fee"><Input value={rateGroup ? formatCurrency(rateGroup.effective_monthly_fee ?? rateGroup.monthly_fee) : ''} disabled /></Form.Item>
          <Form.Item label="Tarif Baru" name="monthly_fee" rules={[{ required: true }]}><MoneyInput /></Form.Item>
          <Form.Item label="Tanggal Efektif" name="effective_from" rules={[{ required: true }]}><DatePicker picker="month" style={{ width: '100%' }} disabledDate={(date) => date.isBefore(dayjs().startOf('month'), 'month')} /></Form.Item>
          <Form.Item label="Alasan Perubahan" name="reason" rules={[{ required: true, min: 3 }]}><Input.TextArea rows={3} /></Form.Item>
        </Form>
      </Modal>

      <Drawer title={detailGroup?.name || 'Detail Billing Group'} open={Boolean(detailGroup) && !memberModal} onClose={() => setDetailGroup(null)} width={850}>
        {detail.data?.data ? <>
          <Descriptions size="small" column={{ xs: 1, sm: 2 }} bordered style={{ marginBottom: 16 }}>
            <Descriptions.Item label="Kode">{detail.data.data.code}</Descriptions.Item>
            <Descriptions.Item label="Status"><StatusBadge type="active" value={detail.data.data.is_active} /></Descriptions.Item>
            <Descriptions.Item label="Tarif Bulanan">{formatCurrency(detail.data.data.effective_monthly_fee ?? detail.data.data.monthly_fee)}</Descriptions.Item>
            <Descriptions.Item label="Anggota">{detail.data.data.active_members_count ?? 0} unit</Descriptions.Item>
            <Descriptions.Item label="Deskripsi" span={2}>{detail.data.data.description || '-'}</Descriptions.Item>
          </Descriptions>
          <Space style={{ marginBottom: 12 }}>
            <Can permission="billing-groups.manage-members"><Button type="primary" icon={<TeamOutlined />} onClick={() => openMembers(detailGroup)}>Tambah Anggota</Button></Can>
            <Can permission="billing-groups.change-rate"><Button onClick={() => openRate(detailGroup)}>Ubah Tarif</Button></Can>
          </Space>
          <Tabs items={[
            { key: 'members', label: 'Anggota', children: <ResponsiveTable query={members} data={members.data?.data || []} meta={members.data?.meta} columns={memberColumns} rowKey="id" scrollX={900} /> },
            { key: 'rates', label: 'Histori Tarif', children: <Table rowKey="id" size="small" dataSource={rateHistories.data?.data || []} loading={rateHistories.isFetching} columns={[
              { title: 'Tarif Lama', dataIndex: 'old_fee', render: (value) => value == null ? '-' : formatCurrency(value) },
              { title: 'Tarif Baru', dataIndex: 'new_fee', render: formatCurrency },
              { title: 'Efektif', dataIndex: 'effective_from', render: formatDate },
              { title: 'Alasan', dataIndex: 'reason' },
              { title: 'Diubah Oleh', dataIndex: ['changed_by', 'name'], render: (value) => value || '-' },
            ]} /> },
            { key: 'activity', label: 'Aktivitas', children: <Table rowKey="id" size="small" dataSource={activities.data?.data || []} loading={activities.isFetching} locale={{ emptyText: <Empty description="Belum ada aktivitas" /> }} columns={[
              { title: 'Aktivitas', dataIndex: 'activity' },
              { title: 'Aksi', dataIndex: 'action' },
              { title: 'Pengguna', dataIndex: 'user_name' },
              { title: 'Waktu', dataIndex: 'created_at', render: formatDateTime },
            ]} /> },
          ]} />
        </> : <Empty description="Memuat detail grup" />}
      </Drawer>

      <Modal title="Tambah Unit ke Grup" open={memberModal} onCancel={() => { setMemberModal(false); setSelectedUnitIds([]); }} onOk={() => assignUnits.mutate()} confirmLoading={assignUnits.isPending} width={900} destroyOnHidden>
        <Alert type="info" showIcon message="Unit terpilih menggunakan tarif Billing Group mulai tanggal efektif. Tagihan yang sudah dibuat tidak berubah." style={{ marginBottom: 16 }} />
        <Space wrap style={{ marginBottom: 12 }}>
          <Input.Search allowClear placeholder="Cari unit atau pemilik" value={unitSearch} onChange={(event) => { setUnitSearch(event.target.value); setUnitPage(1); }} style={{ width: 260 }} />
          <Select allowClear placeholder="Semua cluster" value={unitClusterId} onChange={(value) => { setUnitClusterId(value); setUnitPage(1); }} options={(clusters.data?.data || []).map((cluster) => ({ value: cluster.id, label: cluster.name }))} style={{ width: 180 }} />
          <Input allowClear placeholder="Blok" value={unitBlock} onChange={(event) => { setUnitBlock(event.target.value); setUnitPage(1); }} style={{ width: 110 }} />
          <DatePicker picker="month" value={effectiveFrom} onChange={(date) => date && setEffectiveFrom(date.startOf('month'))} disabledDate={(date) => date.isBefore(dayjs().startOf('month'), 'month')} />
        </Space>
        <Table
          rowKey="id"
          size="small"
          loading={availableUnits.isFetching}
          dataSource={availableUnits.data?.data || []}
          rowSelection={{ selectedRowKeys: selectedUnitIds, onChange: setSelectedUnitIds, preserveSelectedRowKeys: true }}
          columns={[
            { title: 'Cluster', dataIndex: 'cluster_name' },
            { title: 'Blok', dataIndex: 'block', width: 80 },
            { title: 'Unit', dataIndex: 'id', width: 110 },
            { title: 'Pemilik/Penghuni', dataIndex: 'owner_name', render: (value) => value || '-' },
            { title: 'Tarif Cluster', dataIndex: 'cluster_fee', align: 'right', render: formatCurrency },
            { title: 'Tarif Grup', render: () => formatCurrency(detail.data?.data?.monthly_fee) },
          ]}
          pagination={{ current: unitPage, pageSize: 10, total: availableUnits.data?.meta?.total || 0, showSizeChanger: false, onChange: setUnitPage }}
          scroll={{ x: 780 }}
        />
        <div style={{ marginTop: 8 }}>{selectedUnitIds.length} unit dipilih</div>
      </Modal>

      <Modal title={`Pindahkan Unit ${transferTarget?.unit_id || ''}`} open={Boolean(transferTarget)} onCancel={() => setTransferTarget(null)} onOk={() => transferForm.submit()} confirmLoading={transferUnits.isPending} destroyOnHidden>
        <Form form={transferForm} layout="vertical" onFinish={(values) => Modal.confirm({ title: 'Pindahkan unit?', content: 'Keanggotaan lama akan ditutup sehari sebelum tanggal efektif transfer.', onOk: () => transferUnits.mutate(values) })}>
          <Form.Item label="Billing Group Tujuan" name="to_billing_group_id" rules={[{ required: true }]}><Select options={(groupOptions.data?.data || []).filter((group) => group.id !== detailGroup?.id).map((group) => ({ value: group.id, label: `${group.code} - ${group.name}` }))} /></Form.Item>
          <Form.Item label="Tanggal Efektif" name="effective_from" rules={[{ required: true }]}><DatePicker picker="month" style={{ width: '100%' }} disabledDate={(date) => date.isBefore(dayjs().startOf('month'), 'month')} /></Form.Item>
        </Form>
      </Modal>

      <Modal title={`Akhiri Membership ${removalTarget?.unit_id || ''}`} open={Boolean(removalTarget)} onCancel={() => setRemovalTarget(null)} onOk={() => removeUnit.mutate()} confirmLoading={removeUnit.isPending}>
        <p>Membership akan berakhir pada tanggal yang dipilih. Histori keanggotaan tetap disimpan.</p>
        <DatePicker picker="month" value={effectiveUntil} onChange={(date) => date && setEffectiveUntil(date.endOf('month'))} disabledDate={(date) => date.isBefore(dayjs().startOf('month'), 'month') || (removalTarget && date.isBefore(dayjs(removalTarget.effective_from).startOf('month'), 'month'))} />
      </Modal>
    </section>
  );
}
