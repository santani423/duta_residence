import { formatBillingType } from '../../utils/format.js';
import {
  Alert,
  Button,
  Card,
  DatePicker,
  Descriptions,
  Divider,
  Drawer,
  Form,
  Grid,
  Image,
  Input,
  Modal,
  Popconfirm,
  Select,
  Space,
  Statistic,
  Tabs,
  Tag,
  Timeline,
  Tooltip,
  Typography,
  Upload,
  message,
} from 'antd';
import {
  CheckOutlined,
  CloudUploadOutlined,
  CopyOutlined,
  DownloadOutlined,
  EyeOutlined,
  LinkOutlined,
  PlusOutlined,
  ReloadOutlined,
} from '@ant-design/icons';
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect, useMemo, useState } from 'react';
import { useLocation, useNavigate, useParams } from 'react-router-dom';
import dayjs from 'dayjs';
import PageHeader from '../../components/common/PageHeader.jsx';
import DashboardRangePicker from '../../components/common/DashboardRangePicker.jsx';
import FilterBar from '../../components/common/FilterBar.jsx';
import { EmptyData, ErrorState, LoadingState } from '../../components/common/ApiState.jsx';
import StatusBadge from '../../components/common/StatusBadge.jsx';
import NotificationInbox from '../../components/notifications/NotificationInbox.jsx';
import NotificationListItem from '../../components/notifications/NotificationListItem.jsx';
import { notificationSources } from '../../components/notifications/notificationSources.js';
import ResponsiveTable from '../../components/tables/ResponsiveTable.jsx';
import { api, storageUrl } from '../../services/estateApi.js';
import { useTableState } from '../../hooks/useTableState.js';
import useDashboardRange from '../../hooks/useDashboardRange.js';
import { compactText, formatCurrency, formatDate, formatDateTime, formatNotificationType, formatPaymentMethod, formatPeriod } from '../../utils/format.js';
import { getApiErrorMessage, mapValidationErrors } from '../../utils/apiError.js';
import { confirmPayment } from '../../utils/confirmPayment.js';
import { downloadBlob } from '../../utils/download.js';
import { useThemeMode } from '../../state/ThemeContext.jsx';
import MoneyInput from '../../components/common/MoneyInput.jsx';
import PayerNameField, { PayerNameInput } from '../../components/common/PayerNameField.jsx';
import { cleanPayerName } from '../../utils/payerName.js';

// Download errors used to surface as unhandled promise rejections (the button just did nothing).
async function saveDownload(request, filename) {
  try {
    downloadBlob(await request(), filename);
  } catch (error) {
    message.error(getApiErrorMessage(error, 'Gagal mengunduh dokumen'));
  }
}

const invoiceStatuses = ['unpaid', 'pending', 'partially_paid', 'paid', 'overdue', 'cancelled'];
const paymentStatuses = ['pending', 'waiting_verification', 'paid', 'failed', 'expired', 'cancelled', 'rejected', 'refunded'];
const gateways = [
  { value: 'xendit', label: 'Xendit' },
  { value: 'midtrans', label: 'Midtrans' },
  { value: 'manual', label: 'Transfer' },
];

// Kepemilikan unit bisa berubah kapan saja dari sisi admin; halaman ini menampilkan
// data yang terikat kepemilikan tsb jadi disegarkan berkala + saat tab difokuskan lagi,
// supaya penghuni tidak perlu refresh manual atau login ulang untuk melihat perubahan.
const OWNERSHIP_SENSITIVE_QUERY_OPTIONS = { refetchInterval: 30000, refetchOnWindowFocus: true };

function unwrapQuery(query) {
  return query.data?.data;
}

function asList(value) {
  return Array.isArray(value) ? value : [];
}

function StatCard({ title, value, suffix, loading }) {
  return (
    <Card>
      <Statistic title={title} value={loading ? 0 : value || 0} suffix={suffix} />
    </Card>
  );
}

// Nomor VA dipakai sebagai identitas pembayaran tagihan bulanan unit, jadi
// selalu ditampilkan dengan tombol salin di setiap tempat ia muncul.
function vaNumberValue(vaNumber) {
  if (!vaNumber) return <Typography.Text type="secondary">Belum tersedia</Typography.Text>;

  return (
    <Space>
      <Typography.Text copyable strong>{vaNumber}</Typography.Text>
      <Button size="small" icon={<CopyOutlined />} onClick={() => navigator.clipboard?.writeText(vaNumber)}>Salin</Button>
    </Space>
  );
}

function InfoList({ data = {} }) {
  return (
    <Descriptions bordered column={{ xs: 1, md: 2 }} size="small">
      {Object.entries(data).map(([label, value]) => (
        <Descriptions.Item key={label} label={label}>{compactText(value)}</Descriptions.Item>
      ))}
    </Descriptions>
  );
}

function PaymentConfigCard({ config, total, invoiceNumber, onProvider, vaNumber, payerName, onPayerNameChange }) {
  const available = config?.available_methods || config?.enabled_gateways || [config?.active_gateway].filter(Boolean);
  const manual = config?.manual_payment;

  return (
    <Card title="Metode Pembayaran">
      <Space direction="vertical" style={{ width: '100%' }} size="middle">
        <Alert
          type={config?.is_active === false ? 'warning' : 'info'}
          showIcon
          message={`Gateway aktif: ${config?.active_gateway || '-'}`}
          description="Pilihan pembayaran mengikuti konfigurasi Admin dan diambil dari API."
        />
        {vaNumber !== undefined ? (
          <Descriptions bordered column={1} size="small">
            <Descriptions.Item label="Nomor Virtual Account (VA)">{vaNumberValue(vaNumber)}</Descriptions.Item>
          </Descriptions>
        ) : null}
        {manual ? (
          <Descriptions bordered column={1} size="small">
            <Descriptions.Item label="Bank">{manual.bank_name}</Descriptions.Item>
            <Descriptions.Item label="Nomor rekening">
              <Space>
                <Typography.Text copyable>{manual.account_number}</Typography.Text>
                <Button size="small" icon={<CopyOutlined />} onClick={() => navigator.clipboard?.writeText(manual.account_number || '')}>Salin</Button>
              </Space>
            </Descriptions.Item>
            <Descriptions.Item label="Nama rekening">{manual.account_name}</Descriptions.Item>
            <Descriptions.Item label="Instruksi">{manual.instructions}</Descriptions.Item>
          </Descriptions>
        ) : null}
        {invoiceNumber ? <Typography.Text>Total {invoiceNumber}: {formatCurrency(total)}</Typography.Text> : null}
        {onProvider ? (
          <Space direction="vertical" style={{ width: '100%' }} size="small">
            <Typography.Text strong>Nama Pembayar</Typography.Text>
            <PayerNameInput value={payerName} onChange={(event) => onPayerNameChange?.(event.target.value)} />
            <Typography.Text type="secondary">Opsional. Isi jika yang membayar bukan pemilik unit, misalnya penyewa atau keluarga.</Typography.Text>
            <Space wrap>
              {available.map((provider) => (
                <Button key={provider} type={provider === config?.active_gateway ? 'primary' : 'default'} onClick={() => onProvider(provider)}>
                  Bayar via {gateways.find((item) => item.value === provider)?.label || provider}
                </Button>
              ))}
            </Space>
          </Space>
        ) : null}
      </Space>
    </Card>
  );
}

function ManualProofPreview({ file }) {
  const originFile = file?.[0]?.originFileObj;
  const url = useMemo(() => (originFile ? URL.createObjectURL(originFile) : null), [originFile]);
  useEffect(() => () => { if (url) URL.revokeObjectURL(url); }, [url]);

  if (!originFile || !url) return null;
  const isImage = originFile.type?.startsWith('image/');
  const isPdf = originFile.type === 'application/pdf';

  return (
    <div style={{ marginTop: 8 }}>
      <Typography.Text type="secondary">Pratinjau bukti pembayaran</Typography.Text>
      {isImage ? (
        <Image src={url} alt="Pratinjau bukti pembayaran" style={{ display: 'block', maxWidth: '100%', maxHeight: 260, marginTop: 4, borderRadius: 8, border: '1px solid #d9d9d9' }} />
      ) : isPdf ? (
        <div style={{ marginTop: 4 }}>
          <iframe title="Pratinjau bukti pembayaran" src={url} style={{ width: '100%', height: 320, border: '1px solid #d9d9d9', borderRadius: 8 }} />
        </div>
      ) : (
        <Alert style={{ marginTop: 4 }} type="info" showIcon message={originFile.name} description="Berkas siap dikirim." />
      )}
    </div>
  );
}

function ManualProofDrawer({ payment, open, onClose }) {
  const [form] = Form.useForm();
  const queryClient = useQueryClient();
  const proofFile = Form.useWatch('proof', form);
  const upload = useMutation({
    mutationFn: (values) => {
      const formData = new FormData();
      formData.append('sender_name', values.sender_name);
      formData.append('sender_bank', values.sender_bank);
      formData.append('sender_account_number', values.sender_account_number);
      formData.append('amount', values.amount);
      formData.append('manual_transfer_date', values.manual_transfer_date.format('YYYY-MM-DD'));
      formData.append('proof', values.proof[0].originFileObj);
      if (values.manual_notes) formData.append('manual_notes', values.manual_notes);
      const payerName = cleanPayerName(values.payer_name);
      if (payerName) formData.append('payer_name', payerName);
      return api.resident.uploadManualProof(payment.id, formData);
    },
    onSuccess: () => {
      message.success('Bukti pembayaran berhasil dikirim dan sedang menunggu verifikasi.');
      queryClient.invalidateQueries({ queryKey: ['resident-payments'] });
      queryClient.invalidateQueries({ queryKey: ['resident-payment', payment?.id] });
      form.resetFields();
      onClose();
    },
    onError: (error) => {
      form.setFields(mapValidationErrors(error));
      message.error(getApiErrorMessage(error));
    },
  });

  function confirmSubmit(values) {
    Modal.confirm({
      title: 'Kirim bukti pembayaran?',
      content: `Nominal ${formatCurrency(values.amount)} akan dikirim sebagai bukti pembayaran untuk ${payment?.invoice_number}. Pastikan data dan bukti sudah benar sebelum mengirim.`,
      okText: 'Kirim',
      cancelText: 'Periksa Lagi',
      onOk: () => upload.mutate(values),
    });
  }

  return (
    <Drawer title="Upload Bukti Pembayaran" open={open} onClose={onClose} width={560} extra={<Button type="primary" loading={upload.isPending} onClick={() => form.submit()}>Kirim</Button>} destroyOnHidden>
      <Alert type="info" showIcon message={payment?.invoice_number} description={`Total tagihan: ${formatCurrency(payment?.total)} · Status: ${payment?.status || '-'}`} />
      {asList(payment?.billings).length ? (
        <Descriptions size="small" bordered column={1} style={{ marginTop: 12 }}>
          {asList(payment.billings).map((billing) => (
            <Descriptions.Item key={billing.id} label={billing.invoice_number}>
              Periode {formatPeriod(billing.year, billing.month)} · {billing.billing_type} · Jatuh tempo {formatDate(billing.due_date)}
                            Periode {formatPeriod(billing.year, billing.month)} · {formatBillingType(billing.billing_type)} · Jatuh tempo {formatDate(billing.due_date)}
              <br />Pokok {formatCurrency(billing.principal_amount)} · Denda {formatCurrency(billing.penalty_amount)}
              {billing.description ? <><br />Keterangan: {billing.description}</> : null}
            </Descriptions.Item>
          ))}
        </Descriptions>
      ) : null}
      <Form form={form} layout="vertical" className="section-row" initialValues={{ amount: payment?.total, manual_transfer_date: dayjs(), payer_name: payment?.payer_name }} onFinish={confirmSubmit}>
        <Form.Item label="Nama pengirim" name="sender_name" rules={[{ required: true }]}><Input /></Form.Item>
        <Form.Item label="Bank pengirim" name="sender_bank" rules={[{ required: true }]}><Input /></Form.Item>
        <Form.Item label="Nomor rekening pengirim" name="sender_account_number" rules={[{ required: true }]}><Input /></Form.Item>
        <PayerNameField />
        <Form.Item label="Nominal transfer" name="amount" rules={[{ required: true, type: 'number', min: Number(payment?.total) || 0, message: `Nominal minimal ${formatCurrency(payment?.total)}` }]}>
          <MoneyInput min={Number(payment?.total) || 0} />
        </Form.Item>
        <Form.Item label="Tanggal transfer" name="manual_transfer_date" rules={[{ required: true }]}><DatePicker style={{ width: '100%' }} /></Form.Item>
        <Form.Item
          label="Bukti pembayaran"
          name="proof"
          valuePropName="fileList"
          getValueFromEvent={(event) => event?.fileList}
          rules={[{ required: true, message: 'Bukti pembayaran wajib diunggah' }]}
          extra="Format: JPG, JPEG, PNG, atau PDF. Maksimal ukuran mengikuti konfigurasi sistem."
        >
          <Upload.Dragger beforeUpload={() => false} maxCount={1} accept=".jpg,.jpeg,.png,.pdf">
            <p className="ant-upload-drag-icon"><CloudUploadOutlined /></p>
            <p>Ambil foto, pilih dari galeri, atau pilih file PDF</p>
          </Upload.Dragger>
        </Form.Item>
        <ManualProofPreview file={proofFile} />
        <Form.Item label="Catatan" name="manual_notes"><Input.TextArea rows={3} /></Form.Item>
      </Form>
    </Drawer>
  );
}

function useResidentPaymentActions() {
  const navigate = useNavigate();
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: ({ invoiceId, invoiceIds, provider, payerName }) => {
      const ids = invoiceIds || (invoiceId ? [invoiceId] : []);
      const payload = { provider, payer_name: cleanPayerName(payerName) };
      return ids.length > 1
        ? api.resident.createBulkPayment(ids, payload)
        : api.resident.createPayment(ids[0], payload);
    },
    onSuccess: (response) => {
      const payment = response.data;
      queryClient.invalidateQueries({ queryKey: ['resident-dashboard'] });
      queryClient.invalidateQueries({ queryKey: ['resident-bills'] });
      queryClient.invalidateQueries({ queryKey: ['resident-payments'] });
      message.success('Transaksi pembayaran berhasil dibuat.');
      if (payment.payment_url) {
        window.location.assign(payment.payment_url);
      } else {
        navigate(`/resident/payments/${payment.id}`);
      }
    },
    onError: (error) => message.error(getApiErrorMessage(error)),
  });
}

function ResidentDashboard() {
  const navigate = useNavigate();
  const { range, setRange, start, end, presets } = useDashboardRange();
  const query = useQuery({
    queryKey: ['resident-dashboard', start, end],
    queryFn: () => api.resident.dashboard({ start, end }),
    placeholderData: keepPreviousData,
    ...OWNERSHIP_SENSITIVE_QUERY_OPTIONS,
  });
  const data = unwrapQuery(query) || {};
  const billing = data.billing_summary || {};
  const payment = data.payment_summary || {};
  const services = data.service_summary || {};
  const balance = data.balance || {};

  if (query.isLoading) return <LoadingState rows={10} />;
  if (query.isError) return <ErrorState error={query.error} onRetry={query.refetch} />;

  return (
    <section>
      <PageHeader
        title="Dashboard Penghuni"
        subtitle="Ringkasan akun, unit, tagihan, pembayaran, layanan, dan aktivitas Anda."
        breadcrumbs={[{ label: 'Penghuni' }, { label: 'Dashboard' }]}
        onRefresh={query.refetch}
        extra={<DashboardRangePicker value={range} onChange={setRange} presets={presets} />}
      />
      {balance.available > 0 ? (
        <Card className="section-row">
          <Space align="center" wrap style={{ justifyContent: 'space-between', width: '100%' }}>
            <Statistic title="Saldo Anda" value={balance.available} formatter={(value) => formatCurrency(value)} valueStyle={{ color: '#1677ff' }} />
            <Button type="primary" onClick={() => navigate('/resident/balance')}>Kelola Saldo</Button>
          </Space>
        </Card>
      ) : null}
      <div className="resident-grid resident-grid-4">
        <StatCard title="Total Tagihan Aktif" value={billing.active_total} loading={query.isFetching} />
        <StatCard title="Belum Dibayar" value={billing.unpaid_count} suffix="invoice" />
        <StatCard title="Jatuh Tempo" value={billing.overdue_count} suffix="invoice" />
        <StatCard title="Pembayaran Berhasil" value={payment.successful_period} />
        <StatCard title="Sedang Diproses" value={payment.processing_count} suffix="transaksi" />
        <StatCard title="Menunggu Verifikasi" value={payment.manual_waiting_count} suffix="manual" />
        <StatCard title="Komplain Aktif" value={services.active_complaints} />
      </div>
      <div className="resident-grid resident-grid-2 section-row">
        <Card title="Informasi Penghuni"><InfoList data={{ Nama: data.resident?.name, Email: data.resident?.email, Telepon: data.resident?.phone, 'Nomor Penghuni': data.resident?.resident_number, Status: data.resident?.status }} /></Card>
        <Card title="Estate dan Unit"><InfoList data={{ Estate: data.estate?.name, Cluster: data.estate?.cluster, Unit: data.property?.unit_label, 'Tipe Properti': data.property?.property_type, Hunian: data.property?.occupancy }} /></Card>
      </div>
      <Card className="section-row">
        <Space wrap>
          <Button type="primary" onClick={() => navigate('/resident/bills')}>Pembayaran Cepat</Button>
          <Button onClick={() => navigate('/resident/complaints')} icon={<PlusOutlined />}>Buat Komplain</Button>
          <Button onClick={() => navigate('/resident/bills')}>Lihat Tagihan</Button>
          <Button onClick={() => navigate('/resident/payments')}>Riwayat Pembayaran</Button>
          <Button onClick={() => navigate('/resident/balance')}>Saldo Saya</Button>
        </Space>
      </Card>
      <div className="resident-grid resident-grid-3 section-row">
        <Card title="Tagihan Terbaru">{asList(billing.latest).map((item) => <p key={item.id}><Button type="link" onClick={() => navigate(`/resident/invoices/${item.id}`)}>{item.invoice_number}</Button> {formatCurrency(item.total)} <StatusBadge type="transaction" value={item.status} /></p>) || <EmptyData />}</Card>
        <Card title="Pembayaran Terbaru">{asList(payment.latest).map((item) => <p key={item.id}><Button type="link" onClick={() => navigate(`/resident/payments/${item.id}`)}>{item.transaction_number}</Button> {formatCurrency(item.total)} <StatusBadge type="transaction" value={item.status} /></p>)}</Card>
        <Card title="Penggunaan Layanan">{asList(services.usage).map((item) => <p key={item.label}>{item.label}: <strong>{item.value}</strong></p>)}</Card>
        <Card title="Dokumen Terbaru">{asList(data.latest_documents).map((item) => <p key={item.id}>{item.name}<br /><Typography.Text type="secondary">{formatDate(item.created_at)}</Typography.Text></p>)}</Card>
        <Card title="Notifikasi Terbaru">{asList(data.latest_notifications).map((item) => <p key={item.id}><Button type="link" onClick={() => navigate(notificationSources.resident.detailPath(item.id))}>{item.title || item.subject || formatNotificationType(item.type)}</Button>{item.read_status === 'unread' ? <Tag color="blue">Baru</Tag> : null}<br /><Typography.Text type="secondary">{formatDateTime(item.created_at)}</Typography.Text></p>)}</Card>
        <Card title="Aktivitas Terbaru">{asList(data.latest_activity).map((item) => <p key={item.id}>{item.action || item.event}<br /><Typography.Text type="secondary">{formatDateTime(item.created_at)}</Typography.Text></p>)}</Card>
      </div>
    </section>
  );
}

function ProfileForm({ initial, onSaved }) {
  const [form] = Form.useForm();
  const { setMode } = useThemeMode();
  const queryClient = useQueryClient();
  useEffect(() => form.setFieldsValue(initial), [form, initial]);

  const update = useMutation({
    mutationFn: (values) => {
      const formData = new FormData();
      ['name', 'phone', 'email', 'id_card_address', 'language_preference', 'theme_preference'].forEach((key) => {
        if (values[key] !== undefined && values[key] !== null) formData.append(key, values[key]);
      });
      if (values.photo?.[0]?.originFileObj) formData.append('photo', values.photo[0].originFileObj);
      return api.resident.updateProfile(formData);
    },
    onSuccess: (response) => {
      message.success('Profil berhasil diperbarui.');
      if (response.data?.theme_preference) setMode(response.data.theme_preference);
      queryClient.invalidateQueries({ queryKey: ['resident-account'] });
      queryClient.invalidateQueries({ queryKey: ['resident-profile'] });
      onSaved?.();
    },
    onError: (error) => {
      form.setFields(mapValidationErrors(error));
      message.error(getApiErrorMessage(error));
    },
  });

  return (
    <Form form={form} layout="vertical" className="responsive-form" onFinish={update.mutate}>
      <Form.Item label="Nama" name="name" rules={[{ required: true }]}><Input /></Form.Item>
      <Form.Item label="Email" name="email" rules={[{ type: 'email' }]}><Input /></Form.Item>
      <Form.Item label="Nomor telepon" name="phone"><Input /></Form.Item>
      <Form.Item label="Alamat" name="id_card_address"><Input /></Form.Item>
      <Form.Item label="Bahasa" name="language_preference"><Select options={[{ value: 'id', label: 'Indonesia' }, { value: 'en', label: 'English' }]} /></Form.Item>
      <Form.Item label="Tema" name="theme_preference"><Select options={[{ value: 'light', label: 'Light' }, { value: 'dark', label: 'Dark' }, { value: 'system', label: 'System' }]} /></Form.Item>
      <Form.Item label="Foto profil" name="photo" valuePropName="fileList" getValueFromEvent={(event) => event?.fileList} className="full-span">
        <Upload beforeUpload={() => false} maxCount={1} accept=".jpg,.jpeg,.png"><Button icon={<CloudUploadOutlined />}>Pilih Foto</Button></Upload>
      </Form.Item>
      <Form.Item className="full-span"><Button type="primary" htmlType="submit" loading={update.isPending}>Simpan Profil</Button></Form.Item>
    </Form>
  );
}

function ResidentAccount({ mode = 'account' }) {
  const query = useQuery({ queryKey: ['resident-account'], queryFn: api.resident.account, ...OWNERSHIP_SENSITIVE_QUERY_OPTIONS });
  const data = unwrapQuery(query) || {};

  if (query.isLoading) return <LoadingState rows={10} />;
  if (query.isError) return <ErrorState error={query.error} onRetry={query.refetch} />;

  if (mode === 'profile') {
    return (
      <section>
        <PageHeader title="Profil Penghuni" breadcrumbs={[{ label: 'Penghuni' }, { label: 'Profil' }]} onRefresh={query.refetch} />
        <Card><ProfileForm initial={data.account} /></Card>
      </section>
    );
  }

  return (
    <section>
      <PageHeader title="Akun Penghuni" subtitle="Informasi akun, profil, unit, tagihan, pembayaran, dokumen, keamanan, notifikasi, dan aktivitas." breadcrumbs={[{ label: 'Penghuni' }, { label: 'Akun' }]} onRefresh={query.refetch} />
      <Tabs
        items={[
          { key: 'account', label: 'Informasi Akun', children: <Card><InfoList data={{ Nama: data.account?.name, Email: data.account?.email, Telepon: data.account?.phone, 'Nomor Penghuni': data.account?.resident_number, Status: data.account?.status, Estate: data.account?.estate, Unit: data.account?.unit, Bergabung: formatDate(data.account?.joined_at), 'Login Terakhir': formatDateTime(data.account?.last_login_at) }} /></Card> },
          { key: 'profile', label: 'Profil Penghuni', children: <Card><ProfileForm initial={data.account} /></Card> },
          { key: 'property', label: 'Properti atau Unit', children: <Card><InfoList data={{ Estate: data.property?.estate, Cluster: data.property?.cluster, Unit: data.property?.unit_label, Blok: data.property?.block, Kavling: data.property?.lot_number, 'Tipe Properti': data.property?.property_type, Hunian: data.property?.occupancy, 'Luas Bangunan': data.property?.building_area, 'Luas Tanah': data.property?.land_area }} /></Card> },
          { key: 'tenant', label: 'Penyewa & Tagihan', children: <TenantSettingsCard /> },
          { key: 'bills', label: 'Tagihan', children: <InvoiceTable data={data.billings} /> },
          { key: 'payments', label: 'Riwayat Pembayaran', children: <PaymentTable data={data.payments} /> },
          { key: 'methods', label: 'Metode Pembayaran', children: <PaymentConfigCard config={data.payment_methods} /> },
          { key: 'documents', label: 'Dokumen', children: <DocumentList documents={data.documents} /> },
          { key: 'security', label: 'Keamanan Akun', children: <Card><InfoList data={{ 'Login terakhir': formatDateTime(data.security?.last_login_at), 'IP terakhir': data.security?.last_login_ip, 'Tindakan sensitif': 'Memerlukan konfirmasi password dari backend' }} /></Card> },
          { key: 'notifications', label: 'Notifikasi', children: <NotificationList data={data.notifications} /> },
          { key: 'activity', label: 'Aktivitas Akun', children: <ActivityList data={data.activity} /> },
        ]}
      />
    </section>
  );
}

function ResidentProperty() {
  const query = useQuery({ queryKey: ['resident-property'], queryFn: api.resident.property, ...OWNERSHIP_SENSITIVE_QUERY_OPTIONS });
  const properties = asList(unwrapQuery(query));
  return (
    <section>
      <PageHeader title="Properti atau Unit" breadcrumbs={[{ label: 'Penghuni' }, { label: 'Properti' }]} onRefresh={query.refetch} />
      {query.isLoading ? <LoadingState /> : null}
      {!query.isLoading && properties.length === 0 ? (
        <Card><Typography.Text type="secondary">Belum ada unit yang terhubung dengan akun ini.</Typography.Text></Card>
      ) : null}
      <Space direction="vertical" size="middle" style={{ width: '100%' }}>
        {properties.map((data) => (
          <Card key={data.unit_id} title={data.unit_label}>
            <InfoList
              data={{
                Estate: data.estate,
                Cluster: data.cluster,
                Unit: data.unit_label,
                Blok: data.block,
                Kavling: data.lot_number,
                'Nomor Virtual Account (VA)': vaNumberValue(data.va_number),
                'Tipe Properti': data.property_type,
                Hunian: data.occupancy,
                'Luas Bangunan': data.building_area,
                'Luas Tanah': data.land_area,
                'Serah Terima': formatDate(data.handover_date),
                Status: data.status,
              }}
            />
          </Card>
        ))}
      </Space>
    </section>
  );
}

function InvoiceTable({ query, data, onChange, onPay, payDisabledReason, selectedIds, onSelectionChange }) {
  const navigate = useNavigate();
  const items = data || query?.data?.data || [];
  const payableIds = items.filter((row) => ['unpaid', 'overdue'].includes(row.status)).map((row) => row.id);

  const rowSelection = onSelectionChange ? {
    selectedRowKeys: selectedIds,
    getCheckboxProps: (row) => ({ disabled: !['unpaid', 'overdue'].includes(row.status) || Boolean(payDisabledReason) }),
    onSelect: (row, selected) => {
      const index = payableIds.indexOf(row.id);
      if (index === -1) return;
      onSelectionChange(selected ? payableIds.slice(0, index + 1) : payableIds.slice(0, index));
    },
    onSelectAll: (selected) => onSelectionChange(selected ? payableIds : []),
  } : undefined;

  return (
    <Card>
      <ResponsiveTable
        query={query}
        data={data}
        onChange={onChange}
        scrollX={1280}
        rowSelection={rowSelection}
        columns={[
          { title: 'Invoice', dataIndex: 'invoice_number', width: 150, fixed: 'left' },
          { title: 'Jenis', dataIndex: 'billing_type', width: 130 },
                    { title: 'Jenis', dataIndex: 'billing_type', render: formatBillingType, width: 150 },
          { title: 'Keterangan', dataIndex: 'description', width: 220, render: (value) => value || '-' },
          { title: 'Periode', dataIndex: 'period', width: 110 },
          { title: 'Terbit', dataIndex: 'issued_at', render: formatDate, width: 130 },
          { title: 'Jatuh Tempo', dataIndex: 'due_date', render: formatDate, width: 130 },
          { title: 'Subtotal', dataIndex: 'subtotal', render: formatCurrency, width: 130 },
          { title: 'Admin', dataIndex: 'admin_fee', render: formatCurrency, width: 120 },
          { title: 'Total', dataIndex: 'total', render: formatCurrency, width: 140 },
          { title: 'Status', dataIndex: 'status', render: (value) => <StatusBadge type="transaction" value={value} />, width: 150 },
          {
            title: 'Aksi',
            fixed: 'right',
            width: 260,
            render: (_, row) => (
              <Space>
                <Button size="small" icon={<EyeOutlined />} onClick={() => navigate(`/resident/invoices/${row.id}`)}>Detail</Button>
                <Tooltip title={payDisabledReason || (row.is_next_payable === false ? 'Lunasi tagihan yang lebih lama terlebih dahulu.' : undefined)}>
                  <Button
                    size="small"
                    type="primary"
                    disabled={!['unpaid', 'overdue'].includes(row.status) || Boolean(payDisabledReason) || row.is_next_payable === false}
                    onClick={() => onPay?.(row)}
                  >
                    Bayar
                  </Button>
                </Tooltip>
                <Button size="small" icon={<DownloadOutlined />} onClick={() => saveDownload(() => api.resident.downloadInvoice(row.id), `${row.invoice_number}.pdf`)}>PDF</Button>
              </Space>
            ),
          },
        ]}
      />
    </Card>
  );
}

function ResidentBills() {
  const table = useTableState();
  const query = useQuery({ queryKey: ['resident-bills', table.params], queryFn: () => api.resident.bills(table.params) });
  const config = useQuery({ queryKey: ['resident-payment-config'], queryFn: api.resident.paymentConfig });
  const tenantQuery = useQuery({ queryKey: ['resident-tenant'], queryFn: api.resident.tenantInfo, ...OWNERSHIP_SENSITIVE_QUERY_OPTIONS });
  const createPayment = useResidentPaymentActions();
  const [paying, setPaying] = useState(null);
  const [selectedIds, setSelectedIds] = useState([]);
  const [payerName, setPayerName] = useState('');
  const configData = unwrapQuery(config);
  const tenantData = unwrapQuery(tenantQuery) || {};
  const rows = query.data?.data || [];
  const canPay = tenantData.has_tenant
    ? (tenantData.is_owner ? tenantData.billing_payer !== 'penyewa' : tenantData.billing_payer === 'penyewa')
    : true;
  const payDisabledReason = canPay ? undefined : `Pembayaran unit ini hanya dapat dilakukan oleh ${tenantData.billing_payer === 'penyewa' ? 'penyewa' : 'pemilik'} sesuai pengaturan penanggung jawab tagihan.`;
  const selectedRows = rows.filter((row) => selectedIds.includes(row.id));
  const selectedTotal = selectedRows.reduce((sum, row) => sum + Number(row.total || 0), 0);

  function payRow(row) {
    setPayerName('');
    setPaying({ invoiceIds: [row.id], invoice_number: row.invoice_number, total: row.total });
  }

  function paySelected() {
    setPayerName('');
    setPaying({ invoiceIds: selectedIds, invoice_number: `${selectedIds.length} tagihan`, total: selectedTotal });
  }

  function pay(provider) {
    const target = paying;
    confirmPayment({
      content: `Pembayaran ${target.invoice_number} senilai ${formatCurrency(target.total)} via ${provider} akan diproses.`,
      onOk: () => {
        setPaying(null);
        setSelectedIds([]);
        return createPayment.mutateAsync({ invoiceIds: target.invoiceIds, provider, payerName });
      },
    });
  }

  return (
    <section>
      <PageHeader title="Tagihan Penghuni" subtitle="Cari, filter, sortir, dan bayar invoice milik Anda." breadcrumbs={[{ label: 'Penghuni' }, { label: 'Tagihan' }]} onRefresh={query.refetch} />
      <div className="resident-grid resident-grid-2 section-row">
        <StatCard title="Total Tagihan" value={formatCurrency(query.data?.meta?.total_outstanding)} loading={query.isFetching} />
        <StatCard title="Invoice Belum Lunas" value={query.data?.meta?.unpaid_count ?? 0} suffix="invoice" loading={query.isFetching} />
      </div>
      <FilterBar>
        <Input allowClear placeholder="Cari invoice atau jenis" value={table.search} onChange={(event) => table.setSearch(event.target.value)} className="filter-input" />
        <Select allowClear placeholder="Status" value={table.filters.status} onChange={(value) => table.setFilters({ ...table.filters, status: value })} options={invoiceStatuses.map((value) => ({ value, label: value }))} className="filter-input" />
        <Input placeholder="Periode YYYY-MM" value={table.filters.period} onChange={(event) => table.setFilters({ ...table.filters, period: event.target.value || undefined })} className="filter-input" />
      </FilterBar>
      {selectedIds.length > 0 ? (
        <Alert
          className="section-row"
          type="info"
          showIcon
          message={`${selectedIds.length} tagihan dipilih · Total ${formatCurrency(selectedTotal)}`}
          description="Pilih tagihan mulai dari yang paling lama secara berurutan, tanpa melompati bulan yang belum dibayar."
          action={<Button type="primary" disabled={Boolean(payDisabledReason)} onClick={paySelected}>Bayar Tagihan Terpilih</Button>}
        />
      ) : null}
      <InvoiceTable query={query} onChange={table.handleTableChange} onPay={payRow} payDisabledReason={payDisabledReason} selectedIds={selectedIds} onSelectionChange={setSelectedIds} />
      <Modal title="Pilih Metode Pembayaran" open={Boolean(paying)} onCancel={() => setPaying(null)} footer={null}>
        <PaymentConfigCard config={configData} total={paying?.total} invoiceNumber={paying?.invoice_number} onProvider={pay} payerName={payerName} onPayerNameChange={setPayerName} />
      </Modal>
    </section>
  );
}

const BALANCE_TYPE_LABELS = {
  overpayment: 'Kelebihan Pembayaran',
  refund_credit: 'Kredit Refund',
  manual_credit: 'Penyesuaian Kredit',
  balance_usage: 'Penggunaan Saldo',
  manual_debit: 'Penyesuaian Debit',
  refund_debit: 'Debit Refund',
  reversal: 'Reversal',
};

function formatBalanceType(value) {
  return BALANCE_TYPE_LABELS[value] || value;
}

function ResidentBalance() {
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const table = useTableState();
  const query = useQuery({ queryKey: ['resident-balance'], queryFn: api.resident.balance, ...OWNERSHIP_SENSITIVE_QUERY_OPTIONS });
  const ledgerQuery = useQuery({ queryKey: ['resident-balance-ledger', table.params], queryFn: () => api.resident.balanceLedger(table.params) });
  const data = unwrapQuery(query) || {};
  const [previewOpen, setPreviewOpen] = useState(false);

  const preview = useMutation({
    mutationFn: () => api.resident.previewBalanceUsage(),
    onSuccess: () => setPreviewOpen(true),
    onError: (error) => message.error(getApiErrorMessage(error)),
  });

  const useBalance = useMutation({
    mutationFn: () => api.resident.useBalance(),
    onSuccess: () => {
      message.success('Saldo berhasil digunakan untuk membayar tagihan.');
      setPreviewOpen(false);
      queryClient.invalidateQueries({ queryKey: ['resident-balance'] });
      queryClient.invalidateQueries({ queryKey: ['resident-balance-ledger'] });
      queryClient.invalidateQueries({ queryKey: ['resident-dashboard'] });
      queryClient.invalidateQueries({ queryKey: ['resident-bills'] });
      queryClient.invalidateQueries({ queryKey: ['resident-payments'] });
    },
    onError: (error) => message.error(getApiErrorMessage(error)),
  });

  const previewData = preview.data?.data;

  if (query.isLoading) return <LoadingState rows={8} />;
  if (query.isError) return <ErrorState error={query.error} onRetry={query.refetch} />;

  return (
    <section>
      <PageHeader title="Saldo Saya" subtitle="Saldo kredit dari kelebihan pembayaran atau penyesuaian, dan riwayat penggunaannya." breadcrumbs={[{ label: 'Penghuni' }, { label: 'Saldo' }]} onRefresh={query.refetch} />
      <Card className="section-row">
        <Space align="center" wrap style={{ justifyContent: 'space-between', width: '100%' }}>
          <Statistic title="Saldo Tersedia" value={data.available_balance || 0} formatter={(value) => formatCurrency(value)} valueStyle={{ color: '#1677ff', fontSize: 32 }} />
          <Space wrap>
            <Button onClick={() => navigate('/resident/bills')}>Lihat Tagihan</Button>
            <Button type="primary" disabled={!data.available_balance} loading={preview.isPending} onClick={() => preview.mutate()}>
              Gunakan Saldo untuk Bayar Tagihan
            </Button>
          </Space>
        </Space>
      </Card>
      <Card title="Riwayat Saldo">
        <ResponsiveTable
          query={ledgerQuery}
          onChange={table.handleTableChange}
          scrollX={960}
          columns={[
            { title: 'Tanggal', dataIndex: 'created_at', render: formatDateTime, width: 170, fixed: 'left' },
            { title: 'Jenis', dataIndex: 'type', render: formatBalanceType, width: 170 },
            { title: 'Arah', dataIndex: 'direction', width: 100, render: (value) => <StatusBadge type="balanceDirection" value={value} /> },
            { title: 'Nominal', dataIndex: 'amount', render: formatCurrency, width: 140 },
            { title: 'Saldo Sesudah', dataIndex: 'balance_after', render: formatCurrency, width: 150 },
            { title: 'Referensi', dataIndex: 'receipt_number', width: 150 },
            { title: 'Catatan', dataIndex: 'notes' },
          ]}
        />
      </Card>
      <Modal
        title="Gunakan Saldo untuk Bayar Tagihan"
        open={previewOpen}
        onCancel={() => setPreviewOpen(false)}
        confirmLoading={useBalance.isPending}
        onOk={() => useBalance.mutate()}
        okText="Konfirmasi & Bayar"
        cancelText="Batal"
      >
        {previewData ? (
          <Space direction="vertical" style={{ width: '100%' }} size="middle">
            <InfoList
              data={{
                'Total Tagihan Aktif': formatCurrency(previewData.total_outstanding),
                'Saldo Tersedia': formatCurrency(previewData.balance_available),
                'Saldo yang Digunakan': formatCurrency(previewData.balance_used),
                'Sisa Tagihan Setelah Saldo': formatCurrency(previewData.remaining_outstanding),
                'Saldo Setelah Transaksi': formatCurrency(previewData.new_balance),
              }}
            />
            {asList(previewData.allocations).length ? (
              <div>
                <Typography.Text strong>Tagihan yang akan dibayar:</Typography.Text>
                {previewData.allocations.map((item) => (
                  <p key={item.billing_id}>Periode {item.year}-{String(item.month).padStart(2, '0')}: {formatCurrency(item.total_amount)}</p>
                ))}
              </div>
            ) : (
              <Alert type="info" showIcon message="Tidak ada tagihan aktif yang dapat dibayar saat ini." />
            )}
          </Space>
        ) : <LoadingState rows={4} />}
      </Modal>
    </section>
  );
}

function ResidentInvoiceDetail() {
  const { invoiceId } = useParams();
  const query = useQuery({ queryKey: ['resident-invoice', invoiceId], queryFn: () => api.resident.invoice(invoiceId), enabled: Boolean(invoiceId) });
  const config = useQuery({ queryKey: ['resident-payment-config'], queryFn: api.resident.paymentConfig });
  const tenantQuery = useQuery({ queryKey: ['resident-tenant'], queryFn: api.resident.tenantInfo, ...OWNERSHIP_SENSITIVE_QUERY_OPTIONS });
  const createPayment = useResidentPaymentActions();
  const [payerName, setPayerName] = useState('');
  const data = unwrapQuery(query) || {};
  const configData = unwrapQuery(config);
  const tenantData = unwrapQuery(tenantQuery) || {};
  const canPay = tenantData.has_tenant
    ? (tenantData.is_owner ? tenantData.billing_payer !== 'penyewa' : tenantData.billing_payer === 'penyewa')
    : true;
  const payDisabledReason = canPay
    ? (data.is_next_payable === false ? 'Lunasi tagihan yang lebih lama terlebih dahulu.' : undefined)
    : `Pembayaran unit ini hanya dapat dilakukan oleh ${tenantData.billing_payer === 'penyewa' ? 'penyewa' : 'pemilik'} sesuai pengaturan penanggung jawab tagihan.`;
  const canPayInvoice = ['unpaid', 'overdue'].includes(data.status) && !payDisabledReason;

  function payInvoice(provider) {
    confirmPayment({
      content: `Pembayaran ${data.invoice_number} senilai ${formatCurrency(data.total)}${provider ? ` via ${provider}` : ''} akan diproses.`,
      onOk: () => createPayment.mutateAsync({ invoiceId: data.id, provider, payerName }),
    });
  }

  return (
    <section>
      <PageHeader title="Detail Invoice" breadcrumbs={[{ label: 'Penghuni' }, { label: 'Invoice' }, { label: data.invoice_number || invoiceId }]} onRefresh={query.refetch} />
      {query.isLoading ? <LoadingState rows={8} /> : query.isError ? <ErrorState error={query.error} onRetry={query.refetch} /> : (
        <div className="resident-grid resident-grid-2">
          <Card title={data.invoice_number}>
            <InfoList
              data={{
                Penghuni: data.resident?.name,
                Estate: data.estate?.name,
                Unit: data.unit?.unit_label,
                'Nomor Virtual Account (VA)': vaNumberValue(data.unit?.va_number),
                Periode: data.period,
                'Jatuh Tempo': formatDate(data.due_date),
                Subtotal: formatCurrency(data.subtotal),
                Admin: formatCurrency(data.admin_fee),
                Diskon: formatCurrency(data.discount),
                Total: formatCurrency(data.total),
                Dibayar: formatCurrency(data.total_paid),
                Status: data.status,
              }}
            />
            <Space className="action-row" wrap>
              <Button icon={<DownloadOutlined />} onClick={() => saveDownload(() => api.resident.downloadInvoice(data.id), `${data.invoice_number}.pdf`)}>Download Invoice</Button>
              <Tooltip title={payDisabledReason}>
                <Button
                  type="primary"
                  disabled={!canPayInvoice}
                  onClick={() => payInvoice(configData?.active_gateway)}
                >
                  Bayar Sekarang
                </Button>
              </Tooltip>
            </Space>
          </Card>
          <PaymentConfigCard config={configData} total={data.total} invoiceNumber={data.invoice_number} vaNumber={data.unit?.va_number} onProvider={canPayInvoice ? payInvoice : undefined} payerName={payerName} onPayerNameChange={setPayerName} />
          <Card title="Riwayat Pembayaran" className="resident-wide"><PaymentTable data={data.payment_history} /></Card>
        </div>
      )}
    </section>
  );
}

function PaymentTable({ query, data, onChange }) {
  const navigate = useNavigate();
  const [proof, setProof] = useState(null);
  return (
    <>
      <Card>
        <ResponsiveTable
          query={query}
          data={data}
          onChange={onChange}
          scrollX={1820}
          columns={[
            { title: 'Transaksi', dataIndex: 'transaction_number', width: 190, fixed: 'left' },
            { title: 'Invoice', dataIndex: 'invoice_number', width: 180 },
            { title: 'Gateway', dataIndex: 'payment_gateway', width: 110 },
            { title: 'Metode', dataIndex: 'payment_method', render: (value) => formatPaymentMethod(value), width: 130 },
            { title: 'Nominal', dataIndex: 'total', render: formatCurrency, width: 140 },
            {
              title: 'Status',
              dataIndex: 'status',
              width: 200,
              render: (value, row) => (
                <Space direction="vertical" size={2}>
                  <StatusBadge type="transaction" value={value} />
                  {value === 'rejected' && row.rejection_reason ? <Typography.Text type="danger" style={{ fontSize: 12 }}>{row.rejection_reason}</Typography.Text> : null}
                </Space>
              ),
            },
            { title: 'Bukti', render: (_, row) => (row.manual_proof_path ? <a href={storageUrl(row.manual_proof_path)} target="_blank" rel="noreferrer">Lihat</a> : '-'), width: 90 },
            { title: 'Transaksi', dataIndex: 'created_at', render: formatDateTime, width: 170 },
            { title: 'Dibayar', dataIndex: 'paid_at', render: formatDateTime, width: 170 },
            { title: 'Diverifikasi Oleh', dataIndex: 'verified_by', render: (value) => value || '-', width: 160 },
            {
              title: 'Aksi',
              fixed: 'right',
              width: 280,
              render: (_, row) => (
                <Space>
                  <Button size="small" icon={<EyeOutlined />} onClick={() => navigate(`/resident/payments/${row.id}`)}>Detail</Button>
                  {row.status === 'paid' ? <Button size="small" icon={<DownloadOutlined />} onClick={() => saveDownload(() => api.resident.downloadPaymentReceipt(row.id), `${row.transaction_number}.pdf`)}>Receipt</Button> : null}
                  {row.payment_url && row.status === 'pending' ? <Button size="small" icon={<LinkOutlined />} href={row.payment_url} target="_blank">Lanjut</Button> : null}
                  {row.payment_gateway === 'manual' && ['pending', 'rejected'].includes(row.status) ? <Button size="small" icon={<CloudUploadOutlined />} onClick={() => setProof(row)}>Upload</Button> : null}
                </Space>
              ),
            },
          ]}
        />
      </Card>
      <ManualProofDrawer payment={proof} open={Boolean(proof)} onClose={() => setProof(null)} />
    </>
  );
}

function ResidentPayments() {
  const table = useTableState();
  const query = useQuery({ queryKey: ['resident-payments', table.params], queryFn: () => api.resident.payments(table.params) });
  return (
    <section>
      <PageHeader title="Riwayat Pembayaran" breadcrumbs={[{ label: 'Penghuni' }, { label: 'Pembayaran' }]} onRefresh={query.refetch} />
      <FilterBar>
        <Input allowClear placeholder="Cari transaksi atau invoice" value={table.search} onChange={(event) => table.setSearch(event.target.value)} className="filter-input" />
        <Select allowClear placeholder="Gateway" value={table.filters.provider} onChange={(value) => table.setFilters({ ...table.filters, provider: value })} options={gateways} className="filter-input" />
        <Select allowClear placeholder="Status" value={table.filters.status} onChange={(value) => table.setFilters({ ...table.filters, status: value })} options={paymentStatuses.map((value) => ({ value, label: value }))} className="filter-input" />
      </FilterBar>
      <PaymentTable query={query} onChange={table.handleTableChange} />
    </section>
  );
}

function ResidentPaymentDetail() {
  const { paymentId } = useParams();
  const navigate = useNavigate();
  const query = useQuery({ queryKey: ['resident-payment', paymentId], queryFn: () => api.resident.payment(paymentId), enabled: Boolean(paymentId) });
  const [proofOpen, setProofOpen] = useState(false);
  const data = unwrapQuery(query) || {};
  return (
    <section>
      <PageHeader title="Detail Pembayaran" breadcrumbs={[{ label: 'Penghuni' }, { label: 'Pembayaran' }, { label: data.transaction_number || paymentId }]} onRefresh={query.refetch} />
      {query.isLoading ? <LoadingState rows={8} /> : query.isError ? <ErrorState error={query.error} onRetry={query.refetch} /> : (
        <div className="resident-grid resident-grid-2">
          <Card title={data.transaction_number}>
            {data.status === 'rejected' && data.rejection_reason ? (
              <Alert style={{ marginBottom: 16 }} type="error" showIcon message="Bukti pembayaran ditolak" description={`Alasan: ${data.rejection_reason}`} />
            ) : null}
            <InfoList data={{
              Invoice: data.invoice_number,
              Penghuni: data.resident?.name,
              'Nama Pembayar': data.payer_name || undefined,
              Gateway: data.payment_gateway,
              Metode: formatPaymentMethod(data.payment_method),
              Subtotal: formatCurrency(data.fee_breakdown?.subtotal),
              Admin: formatCurrency(data.fee_breakdown?.admin_fee),
              Total: formatCurrency(data.fee_breakdown?.total),
              'Nominal Dibayar': data.manual_amount ? formatCurrency(data.manual_amount) : undefined,
              'Tanggal Pembayaran': data.manual_transfer_date ? formatDate(data.manual_transfer_date) : undefined,
              Status: data.status,
              'Waktu transaksi': formatDateTime(data.created_at),
              'Waktu pembayaran': formatDateTime(data.paid_at),
              'Diverifikasi Oleh': data.verified_by,
              'Bukti pembayaran': data.manual_proof_path ? <a href={storageUrl(data.manual_proof_path)} target="_blank" rel="noreferrer">Lihat Bukti</a> : undefined,
            }} />
            {data.manual_proof_path && /\.(jpe?g|png)$/i.test(data.manual_proof_path) ? (
              <Image src={storageUrl(data.manual_proof_path)} alt="Bukti pembayaran" style={{ maxWidth: '100%', maxHeight: 320, marginTop: 12, borderRadius: 8, border: '1px solid #d9d9d9' }} />
            ) : null}
            {data.manual_proof_path && /\.pdf$/i.test(data.manual_proof_path) ? (
              <iframe title="Bukti pembayaran" src={storageUrl(data.manual_proof_path)} style={{ width: '100%', height: 320, marginTop: 12, border: '1px solid #d9d9d9', borderRadius: 8 }} />
            ) : null}
            <Space className="action-row" wrap>
              {data.status === 'paid' ? <Button icon={<DownloadOutlined />} onClick={() => saveDownload(() => api.resident.downloadPaymentReceipt(data.id), `${data.transaction_number}.pdf`)}>Download Receipt</Button> : null}
              {data.payment_url && data.status === 'pending' ? <Button icon={<LinkOutlined />} href={data.payment_url} target="_blank">Lanjutkan Pembayaran</Button> : null}
              {data.payment_gateway === 'manual' && ['pending', 'rejected'].includes(data.status) ? <Button icon={<CloudUploadOutlined />} onClick={() => setProofOpen(true)}>{data.status === 'rejected' ? 'Upload Ulang Bukti' : 'Upload Bukti'}</Button> : null}
            </Space>
          </Card>
          <Card title="Riwayat Status">
            <Timeline items={asList(data.status_history).map((item) => ({ children: <span><StatusBadge type="transaction" value={item.status} /> {formatDateTime(item.changed_at)}{item.verified_by ? ` · ${item.verified_by}` : ''}<br />{item.notes}</span> }))} />
          </Card>
          <Card title={`Tagihan (${asList(data.billings).length})`} className="resident-wide">
            {asList(data.billings).length ? (
              <Descriptions bordered column={1} size="small">
                {asList(data.billings).map((billing) => (
                  <Descriptions.Item key={billing.id} label={billing.invoice_number}>
                    <Space direction="vertical" size={2} style={{ width: '100%' }}>
                      <Space wrap style={{ justifyContent: 'space-between', width: '100%' }}>
                        <span>Periode {formatPeriod(billing.year, billing.month)} · {billing.billing_type} · Jatuh tempo {formatDate(billing.due_date)}</span>
                                                <span>Periode {formatPeriod(billing.year, billing.month)} · {formatBillingType(billing.billing_type)} · Jatuh tempo {formatDate(billing.due_date)}</span>
                        <Button size="small" icon={<EyeOutlined />} onClick={() => navigate(`/resident/invoices/${billing.id}`)}>Detail</Button>
                      </Space>
                                                {billing.description ? <span>Keterangan: {billing.description}</span> : null}
                      <span>Pokok {formatCurrency(billing.principal_amount)} · Denda {formatCurrency(billing.penalty_amount)} · Total {formatCurrency(billing.total_amount)}</span>
                    </Space>
                  </Descriptions.Item>
                ))}
              </Descriptions>
            ) : <EmptyData />}
          </Card>
        </div>
      )}
      <ManualProofDrawer payment={data} open={proofOpen} onClose={() => setProofOpen(false)} />
    </section>
  );
}

function ResidentPaymentMethods() {
  const query = useQuery({ queryKey: ['resident-payment-config'], queryFn: api.resident.paymentConfig });
  return (
    <section>
      <PageHeader title="Metode Pembayaran" breadcrumbs={[{ label: 'Penghuni' }, { label: 'Metode Bayar' }]} onRefresh={query.refetch} />
      {query.isLoading ? <LoadingState /> : <PaymentConfigCard config={unwrapQuery(query)} />}
    </section>
  );
}

function ComplaintMaintenancePage({ kind }) {
  const isComplaint = kind === 'complaints';
  const table = useTableState();
  const queryClient = useQueryClient();
  const [open, setOpen] = useState(false);
  const [detail, setDetail] = useState(null);
  const [form] = Form.useForm();
  const [commentForm] = Form.useForm();
  const endpoint = isComplaint ? api.resident.complaints : api.resident.maintenanceRequests;
  const createEndpoint = isComplaint ? api.resident.createComplaint : api.resident.createMaintenanceRequest;
  const detailEndpoint = isComplaint ? api.resident.complaint : api.resident.maintenanceRequest;
  const query = useQuery({ queryKey: [`resident-${kind}`, table.params], queryFn: () => endpoint(table.params) });
  const detailQuery = useQuery({ queryKey: [`resident-${kind}-detail`, detail?.id], queryFn: () => detailEndpoint(detail.id), enabled: Boolean(detail?.id) });
  const detailData = unwrapQuery(detailQuery) || {};

  const create = useMutation({
    mutationFn: (values) => {
      const formData = new FormData();
      Object.entries(values).forEach(([key, value]) => {
        if (key === 'attachment' && value?.[0]?.originFileObj) formData.append(key, value[0].originFileObj);
        else if (key === 'preferred_schedule' && value) formData.append(key, value.format('YYYY-MM-DD HH:mm:ss'));
        else if (value !== undefined && value !== null) formData.append(key, value);
      });
      return createEndpoint(formData);
    },
    onSuccess: () => {
      message.success(isComplaint ? 'Komplain berhasil dibuat.' : 'Permintaan maintenance berhasil dibuat.');
      setOpen(false);
      form.resetFields();
      queryClient.invalidateQueries({ queryKey: [`resident-${kind}`] });
    },
    onError: (error) => {
      form.setFields(mapValidationErrors(error));
      message.error(getApiErrorMessage(error));
    },
  });

  const addComment = useMutation({
    mutationFn: (values) => {
      const formData = new FormData();
      formData.append('body', values.body);
      if (values.attachment?.[0]?.originFileObj) formData.append('attachment', values.attachment[0].originFileObj);
      return api.resident.addComplaintComment(detail.id, formData);
    },
    onSuccess: () => {
      message.success('Komentar dikirim.');
      commentForm.resetFields();
      queryClient.invalidateQueries({ queryKey: [`resident-${kind}-detail`, detail?.id] });
    },
    onError: (error) => message.error(getApiErrorMessage(error)),
  });

  const closeComplaint = useMutation({
    mutationFn: () => api.resident.closeComplaint(detail.id),
    onSuccess: () => {
      message.success('Komplain ditutup.');
      setDetail(null);
      queryClient.invalidateQueries({ queryKey: [`resident-${kind}`] });
    },
    onError: (error) => message.error(getApiErrorMessage(error)),
  });

  const rate = useMutation({
    mutationFn: (values) => api.resident.rateMaintenanceRequest(detail.id, values),
    onSuccess: () => {
      message.success('Rating dikirim.');
      queryClient.invalidateQueries({ queryKey: [`resident-${kind}-detail`, detail?.id] });
    },
    onError: (error) => message.error(getApiErrorMessage(error)),
  });

  return (
    <section>
      <PageHeader
        title={isComplaint ? 'Komplain Penghuni' : 'Maintenance Request'}
        breadcrumbs={[{ label: 'Penghuni' }, { label: isComplaint ? 'Komplain' : 'Maintenance' }]}
        actions={<Button type="primary" icon={<PlusOutlined />} onClick={() => setOpen(true)}>Buat Baru</Button>}
        onRefresh={query.refetch}
      />
      <FilterBar>
        <Input allowClear placeholder="Cari" value={table.search} onChange={(event) => table.setSearch(event.target.value)} className="filter-input" />
        <Select allowClear placeholder="Status" value={table.filters.status} onChange={(value) => table.setFilters({ ...table.filters, status: value })} className="filter-input" options={(isComplaint ? ['submitted', 'in_review', 'in_progress', 'resolved', 'closed', 'rejected'] : ['submitted', 'in_review', 'scheduled', 'in_progress', 'completed', 'closed', 'rejected']).map((value) => ({ value, label: value }))} />
      </FilterBar>
      <Card>
        <ResponsiveTable
          query={query}
          onChange={table.handleTableChange}
          scrollX={920}
          columns={[
            { title: isComplaint ? 'Judul' : 'Kategori', dataIndex: isComplaint ? 'title' : 'category', width: 220, fixed: 'left' },
            { title: 'Prioritas', dataIndex: isComplaint ? 'priority' : 'urgency', width: 120 },
            { title: 'Status', dataIndex: 'status', render: (value) => <StatusBadge type="transaction" value={value} />, width: 150 },
            { title: 'Dibuat', dataIndex: 'created_at', render: formatDateTime, width: 170 },
            { title: 'Aksi', fixed: 'right', width: 130, render: (_, row) => <Button size="small" icon={<EyeOutlined />} onClick={() => setDetail(row)}>Detail</Button> },
          ]}
        />
      </Card>
      <Drawer title={isComplaint ? 'Buat Komplain' : 'Buat Maintenance Request'} open={open} onClose={() => setOpen(false)} width={560} extra={<Button type="primary" loading={create.isPending} onClick={() => form.submit()}>Simpan</Button>} destroyOnHidden>
        <Form form={form} layout="vertical" onFinish={create.mutate} initialValues={{ priority: 'normal', urgency: 'normal' }}>
          {isComplaint ? <Form.Item label="Judul" name="title" rules={[{ required: true }]}><Input /></Form.Item> : null}
          <Form.Item label="Kategori" name="category" rules={[{ required: !isComplaint }]}><Input /></Form.Item>
          <Form.Item label={isComplaint ? 'Prioritas' : 'Urgensi'} name={isComplaint ? 'priority' : 'urgency'} rules={[{ required: true }]}>
            <Select options={(isComplaint ? ['low', 'normal', 'high', 'urgent'] : ['low', 'normal', 'high', 'emergency']).map((value) => ({ value, label: value }))} />
          </Form.Item>
          {!isComplaint ? <Form.Item label="Jadwal yang diinginkan" name="preferred_schedule"><DatePicker showTime style={{ width: '100%' }} /></Form.Item> : null}
          <Form.Item label="Deskripsi" name="description" rules={[{ required: true }]}><Input.TextArea rows={5} /></Form.Item>
          <Form.Item label="Attachment" name="attachment" valuePropName="fileList" getValueFromEvent={(event) => event?.fileList}>
            <Upload beforeUpload={() => false} maxCount={1} accept=".jpg,.jpeg,.png,.pdf"><Button icon={<CloudUploadOutlined />}>Pilih File</Button></Upload>
          </Form.Item>
        </Form>
      </Drawer>
      <Drawer title="Detail" open={Boolean(detail)} onClose={() => setDetail(null)} width={640} destroyOnHidden>
        {detailQuery.isLoading ? <LoadingState /> : (
          <Space direction="vertical" style={{ width: '100%' }} size="middle">
            <InfoList data={{ Judul: detailData.title, Kategori: detailData.category, Deskripsi: detailData.description, Status: detailData.status, 'Jadwal teknisi': formatDateTime(detailData.scheduled_at), 'Catatan teknisi': detailData.technician_notes, Rating: detailData.rating }} />
            {isComplaint ? (
              <>
                <Card title="Komentar">
                  {asList(detailData.comments).map((item) => <p key={item.id}><strong>{item.user?.name}</strong>: {item.body}<br /><Typography.Text type="secondary">{formatDateTime(item.created_at)}</Typography.Text></p>)}
                  <Form form={commentForm} layout="vertical" onFinish={addComment.mutate}>
                    <Form.Item name="body" rules={[{ required: true }]}><Input.TextArea rows={3} placeholder="Tambahkan komentar" /></Form.Item>
                    <Form.Item name="attachment" valuePropName="fileList" getValueFromEvent={(event) => event?.fileList}><Upload beforeUpload={() => false} maxCount={1}><Button icon={<CloudUploadOutlined />}>Attachment</Button></Upload></Form.Item>
                    <Button type="primary" htmlType="submit" loading={addComment.isPending}>Kirim Komentar</Button>
                  </Form>
                </Card>
                <Button danger icon={<CheckOutlined />} disabled={['closed', 'rejected'].includes(detailData.status)} onClick={() => Modal.confirm({ title: 'Tutup komplain?', onOk: closeComplaint.mutate })}>Tutup Komplain</Button>
              </>
            ) : (
              <Card title="Rating Setelah Selesai">
                <Form layout="vertical" onFinish={rate.mutate}>
                  <Form.Item label="Rating" name="rating" rules={[{ required: true }]}><Select options={[1, 2, 3, 4, 5].map((value) => ({ value, label: `${value}` }))} /></Form.Item>
                  <Form.Item label="Catatan" name="rating_notes"><Input.TextArea rows={3} /></Form.Item>
                  <Button type="primary" htmlType="submit" loading={rate.isPending}>Kirim Rating</Button>
                </Form>
              </Card>
            )}
          </Space>
        )}
      </Drawer>
    </section>
  );
}

function DocumentList({ documents, query }) {
  const items = documents || unwrapQuery(query) || [];
  function download(row) {
    const request = row.download_type === 'payment_receipt'
      ? () => api.resident.downloadPaymentReceipt(row.download_id)
      : row.download_type === 'receipt'
        ? () => api.resident.downloadCashReceipt(row.download_id)
        : () => api.resident.downloadInvoice(row.download_id);
    return saveDownload(request, `${row.reference || row.name}.pdf`);
  }
  return (
    <Card>
      <ResponsiveTable
        data={items}
        rowKey="id"
        scrollX={820}
        columns={[
          { title: 'Nama', dataIndex: 'name', fixed: 'left', width: 260 },
          { title: 'Jenis', dataIndex: 'type', width: 120 },
          { title: 'Referensi', dataIndex: 'reference', width: 180 },
          { title: 'Tanggal', dataIndex: 'created_at', render: formatDateTime, width: 180 },
          { title: 'Aksi', fixed: 'right', width: 120, render: (_, row) => <Button size="small" icon={<DownloadOutlined />} onClick={() => download(row)}>Download</Button> },
        ]}
      />
    </Card>
  );
}

function ResidentDocuments() {
  const query = useQuery({ queryKey: ['resident-documents'], queryFn: api.resident.documents });
  return (
    <section>
      <PageHeader title="Dokumen Penghuni" breadcrumbs={[{ label: 'Penghuni' }, { label: 'Dokumen' }]} onRefresh={query.refetch} />
      {query.isLoading ? <LoadingState /> : query.isError ? <ErrorState error={query.error} onRetry={query.refetch} /> : <DocumentList query={query} />}
    </section>
  );
}

function NotificationList({ data, query }) {
  const items = data || query?.data?.data || [];
  const navigate = useNavigate();
  const location = useLocation();
  return (
    <Card>
      {items.length ? items.map((item) => (
        <NotificationListItem
          key={item.id}
          item={item}
          onOpen={() => navigate(notificationSources.resident.detailPath(item.id), { state: { from: { pathname: location.pathname, search: location.search } } })}
        />
      )) : <EmptyData />}
    </Card>
  );
}

function ResidentNotifications() {
  return (
    <NotificationInbox
      source={notificationSources.resident}
      title="Notifikasi Penghuni"
      breadcrumbs={[{ label: 'Penghuni' }, { label: 'Notifikasi' }]}
      typeFilter
    />
  );
}

function ActivityList({ data, query }) {
  const items = data || query?.data?.data || [];
  return (
    <Card>
      {items.length ? <Timeline items={items.map((item) => ({ children: <span><strong>{item.action || item.event}</strong> {item.module ? `di ${item.module}` : ''}<br /><Typography.Text type="secondary">{formatDateTime(item.created_at)} {item.ip_address || ''}</Typography.Text></span> }))} /> : <EmptyData />}
    </Card>
  );
}

function ResidentActivity() {
  const table = useTableState();
  const query = useQuery({ queryKey: ['resident-activity', table.params], queryFn: () => api.resident.activity(table.params) });
  return (
    <section>
      <PageHeader title="Aktivitas Penghuni" breadcrumbs={[{ label: 'Penghuni' }, { label: 'Aktivitas' }]} onRefresh={query.refetch} />
      {query.isLoading ? <LoadingState /> : <ActivityList query={query} />}
    </section>
  );
}

function TenantSettingsCard() {
  const queryClient = useQueryClient();
  const query = useQuery({ queryKey: ['resident-tenant'], queryFn: api.resident.tenantInfo, ...OWNERSHIP_SENSITIVE_QUERY_OPTIONS });
  const data = unwrapQuery(query) || {};
  const [form] = Form.useForm();

  const invalidate = () => queryClient.invalidateQueries({ queryKey: ['resident-tenant'] });

  const createTenant = useMutation({
    mutationFn: api.resident.createTenant,
    onSuccess: (response) => {
      form.resetFields();
      invalidate();
      const account = response?.data?.login_account;
      Modal.success({
        title: 'Akun login penyewa dibuat',
        width: 480,
        content: (
          <div>
            <p>Akun customer otomatis dibuat untuk penyewa ini. Sampaikan detail berikut ke penyewa (password ini hanya ditampilkan sekali):</p>
            <p><strong>Username:</strong> {account?.username}</p>
            <p><strong>Password sementara:</strong> {account?.temporary_password}</p>
          </div>
        ),
      });
    },
    onError: (error) => {
      form.setFields(mapValidationErrors(error));
      message.error(getApiErrorMessage(error));
    },
  });

  const updatePayer = useMutation({
    mutationFn: api.resident.updateBillingPayer,
    onSuccess: () => { message.success('Pengaturan penanggung jawab tagihan disimpan.'); invalidate(); },
    onError: (error) => message.error(getApiErrorMessage(error)),
  });

  const removeTenant = useMutation({
    mutationFn: api.resident.removeTenant,
    onSuccess: () => { message.success('Penyewa berhasil dihapus dari unit.'); invalidate(); },
    onError: (error) => message.error(getApiErrorMessage(error)),
  });

  if (query.isLoading) return <Card><LoadingState /></Card>;
  if (query.isError) return <Card><ErrorState error={query.error} onRetry={query.refetch} /></Card>;

  return (
    <Card title="Penyewa & Penanggung Jawab Tagihan">
      <InfoList data={{
        'Status Anda': data.is_owner ? 'Pemilik' : 'Penyewa',
        'Penanggung jawab tagihan saat ini': data.billing_payer === 'penyewa' ? 'Penyewa' : 'Pemilik',
        'Penyewa terdaftar': data.tenant ? `${data.tenant.name} (${data.tenant.email || data.tenant.phone || '-'})` : 'Belum ada',
      }}
      />

      {!data.is_owner ? (
        <Typography.Text type="secondary">
          Hanya pemilik unit yang dapat mengubah pengaturan penyewa dan penanggung jawab tagihan.
        </Typography.Text>
      ) : (
        <>
          <Divider />
          <Space direction="vertical">
            <Typography.Text strong>Siapa yang membayar tagihan unit ini?</Typography.Text>
            <Select
              value={data.billing_payer}
              disabled={!data.has_tenant}
              style={{ width: 220 }}
              options={[
                { value: 'pemilik', label: 'Pemilik yang membayar' },
                { value: 'penyewa', label: 'Penyewa yang membayar' },
              ]}
              onChange={(value) => updatePayer.mutate({ billing_payer: value })}
            />
          </Space>
          <Divider />
          {data.has_tenant ? (
            <Popconfirm title="Hapus penyewa dari unit ini?" onConfirm={() => removeTenant.mutate()}>
              <Button danger loading={removeTenant.isPending}>Hapus Penyewa</Button>
            </Popconfirm>
          ) : (
            <Form form={form} layout="vertical" className="responsive-form" onFinish={createTenant.mutate}>
              <Form.Item label="Nama Penyewa" name="name" rules={[{ required: true, message: 'Nama wajib diisi' }]}><Input /></Form.Item>
              <Form.Item label="Email" name="email"><Input /></Form.Item>
              <Form.Item label="Telepon" name="phone"><Input /></Form.Item>
              <Form.Item label="Username (opsional)" name="username"><Input /></Form.Item>
              <Form.Item className="full-span"><Button type="primary" htmlType="submit" loading={createTenant.isPending}>Tambah Penyewa</Button></Form.Item>
            </Form>
          )}
        </>
      )}
    </Card>
  );
}

function ResidentSettings() {
  const queryClient = useQueryClient();
  const { setMode } = useThemeMode();
  const query = useQuery({ queryKey: ['resident-settings'], queryFn: api.resident.settings });
  const data = unwrapQuery(query) || {};
  const [form] = Form.useForm();
  useEffect(() => {
    form.setFieldsValue({
      theme_preference: data.theme_preference || 'system',
      language_preference: data.language_preference || 'id',
      ...Object.fromEntries(Object.entries(data.notification_preferences || {}).map(([key, value]) => [`notification_${key}`, value])),
    });
  }, [data, form]);

  const update = useMutation({
    mutationFn: (values) => api.resident.updateSettings({
      theme_preference: values.theme_preference,
      language_preference: values.language_preference,
      notification_preferences: Object.fromEntries(Object.entries(values).filter(([key]) => key.startsWith('notification_')).map(([key, value]) => [key.replace('notification_', ''), Boolean(value)])),
    }),
    onSuccess: (_, values) => {
      setMode(values.theme_preference);
      message.success('Pengaturan disimpan.');
      queryClient.invalidateQueries({ queryKey: ['resident-settings'] });
    },
    onError: (error) => message.error(getApiErrorMessage(error)),
  });

  return (
    <section>
      <PageHeader title="Pengaturan Penghuni" breadcrumbs={[{ label: 'Penghuni' }, { label: 'Pengaturan' }]} onRefresh={query.refetch} />
      <Card>
        {query.isLoading ? <LoadingState /> : (
          <Form form={form} layout="vertical" className="responsive-form" onFinish={update.mutate}>
            <Form.Item label="Tema" name="theme_preference" rules={[{ required: true }]}><Select options={[{ value: 'light', label: 'Light' }, { value: 'dark', label: 'Dark' }, { value: 'system', label: 'System' }]} /></Form.Item>
            <Form.Item label="Bahasa" name="language_preference" rules={[{ required: true }]}><Select options={[{ value: 'id', label: 'Indonesia' }, { value: 'en', label: 'English' }]} /></Form.Item>
            {Object.keys(data.notification_preferences || {}).map((key) => (
              <Form.Item key={key} label={`Notifikasi ${key}`} name={`notification_${key}`}><Select options={[{ value: true, label: 'Aktif' }, { value: false, label: 'Nonaktif' }]} /></Form.Item>
            ))}
            <Form.Item className="full-span"><Button type="primary" htmlType="submit" loading={update.isPending}>Simpan Pengaturan</Button></Form.Item>
          </Form>
        )}
      </Card>
    </section>
  );
}

export default function ResidentPortalPage({ page }) {
  const screens = Grid.useBreakpoint();
  const current = useMemo(() => page, [page]);
  useEffect(() => {
    document.body.classList.toggle('resident-mobile', !screens.md);
    return () => document.body.classList.remove('resident-mobile');
  }, [screens.md]);

  if (current === 'dashboard') return <ResidentDashboard />;
  if (current === 'account') return <ResidentAccount />;
  if (current === 'profile') return <ResidentAccount mode="profile" />;
  if (current === 'property') return <ResidentProperty />;
  if (current === 'bills' || current === 'invoices') return <ResidentBills />;
  if (current === 'balance') return <ResidentBalance />;
  if (current === 'invoice-detail') return <ResidentInvoiceDetail />;
  if (current === 'payments') return <ResidentPayments />;
  if (current === 'payment-detail') return <ResidentPaymentDetail />;
  if (current === 'payment-methods') return <ResidentPaymentMethods />;
  if (current === 'complaints') return <ComplaintMaintenancePage kind="complaints" />;
  if (current === 'maintenance') return <ComplaintMaintenancePage kind="maintenance" />;
  if (current === 'documents') return <ResidentDocuments />;
  if (current === 'notifications') return <ResidentNotifications />;
  if (current === 'activity') return <ResidentActivity />;
  if (current === 'settings') return <ResidentSettings />;
  return <EmptyData description="Halaman penghuni tidak ditemukan." />;
}
