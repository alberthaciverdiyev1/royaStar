<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import {
  paymentsApi,
  type PaymentNotificationLog,
  type PaymentNotificationSettings,
  type PaymentRecord,
  type PaymentSettingInput,
  type PaymentStats,
  type PaymentStatus,
  type PaymentUnconfiguredUser,
  type PaymentUserDetail,
  type PaymentUserRow,
} from '../../api/payments'
import Pagination from '../../components/Pagination.vue'
import Modal from '../../components/Modal.vue'
import Toast from '../../components/Toast.vue'
import { showToast } from '../../stores/toast'
import type { PaginationMeta } from '../../api/types'

type Tab = 'users' | 'history' | 'notifications' | 'settings'

const tabs: { key: Tab; label: string }[] = [
  { key: 'users', label: 'İstifadəçilər' },
  { key: 'history', label: 'Ödəniş tarixçəsi' },
  { key: 'notifications', label: 'Bildiriş tarixçəsi' },
  { key: 'settings', label: 'Bildiriş ayarları' },
]

const activeTab = ref<Tab>('users')
const stats = ref<PaymentStats | null>(null)
const statsLoading = ref(true)

// Users tab
const users = ref<PaymentUserRow[]>([])
const usersMeta = ref<PaginationMeta | null>(null)
const usersLoading = ref(true)
const usersPage = ref(1)
const search = ref('')
const statusFilter = ref('all')
const fromDate = ref('')
const toDate = ref('')
const sort = ref('next_payment_date')
const direction = ref<'asc' | 'desc'>('asc')

// History tab
const history = ref<PaymentRecord[]>([])
const historyMeta = ref<PaginationMeta | null>(null)
const historyLoading = ref(false)
const historyPage = ref(1)
const historyStatus = ref('all')
const historySearch = ref('')
const historyFrom = ref('')
const historyTo = ref('')

// Notifications tab
const logs = ref<PaymentNotificationLog[]>([])
const logsMeta = ref<PaginationMeta | null>(null)
const logsLoading = ref(false)
const logsPage = ref(1)
const logStatus = ref('all')
const logType = ref('')
const logSearch = ref('')
const logFrom = ref('')
const logTo = ref('')

// Settings tab
const settings = ref<PaymentNotificationSettings>({
  payment_notifications_enabled: true,
  payment_notification_time: '10:00',
  payment_notify_5_days: true,
  payment_notify_3_days: true,
  payment_notify_1_day: true,
  payment_notify_due: true,
})
const settingsLoading = ref(false)
const settingsSaving = ref(false)

// Confirm payment modal
const confirmOpen = ref(false)
const confirmTarget = ref<PaymentUserRow | null>(null)
const confirmSaving = ref(false)
const confirmForm = reactive({
  amount: '',
  paid_at: '',
  note: '',
  key: '',
})

// Cancel payment modal
const cancelOpen = ref(false)
const cancelTarget = ref<PaymentRecord | null>(null)
const cancelReason = ref('')
const cancelSaving = ref(false)

// User detail modal
const detailOpen = ref(false)
const detailLoading = ref(false)
const detail = ref<PaymentUserDetail | null>(null)
const remindSending = ref<number | null>(null)

// Assign or edit a user's payment schedule from this page.
const configureOpen = ref(false)
const configureMode = ref<'create' | 'edit'>('create')
const configureSearch = ref('')
const configureUsers = ref<PaymentUnconfiguredUser[]>([])
const configureUsersLoading = ref(false)
const configureSaving = ref(false)
const periodNormalizedFromLegacy = ref(false)
const configureSelectedUser = ref<PaymentUnconfiguredUser | null>(null)
const returnToDetailUserId = ref<number | null>(null)
const configureForm = reactive({
  is_active: true,
  period_days: 30,
  period_unit: 'days' as 'days' | 'months',
  amount: '',
  first_payment_date: '',
  next_payment_date: '',
})

const statusOptions = [
  { value: 'all', label: 'Bütün statuslar' },
  { value: 'ok', label: 'Ödəniş edilib' },
  { value: 'warning', label: 'Ödəniş yaxınlaşır' },
  { value: 'due', label: 'Ödəniş günü' },
  { value: 'overdue', label: 'Gecikib' },
  { value: 'disabled', label: 'Deaktiv' },
]

const sortOptions = [
  { value: 'next_payment_date:asc', label: 'Növbəti ödəniş (yaxın)' },
  { value: 'next_payment_date:desc', label: 'Növbəti ödəniş (uzaq)' },
  { value: 'amount:desc', label: 'Məbləğ (azalan)' },
  { value: 'amount:asc', label: 'Məbləğ (artan)' },
  { value: 'name:asc', label: 'Ad (A–Z)' },
  { value: 'name:desc', label: 'Ad (Z–A)' },
]

const sortValue = computed({
  get: () => `${sort.value}:${direction.value}`,
  set: (value: string) => {
    const [s, d] = value.split(':')
    sort.value = s
    direction.value = d === 'desc' ? 'desc' : 'asc'
    usersPage.value = 1
    fetchUsers()
  },
})

function money(value: string | number | null | undefined): string {
  return Number(value ?? 0).toFixed(2)
}

function formatDate(value: string | null | undefined): string {
  if (!value) return '—'
  const parts = value.slice(0, 10).split('-')
  return parts.length === 3 ? `${parts[2]}.${parts[1]}.${parts[0]}` : value
}

function formatDateTime(value: string | null | undefined): string {
  if (!value) return '—'
  const date = new Date(value)
  return date.toLocaleString('az-AZ', {
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
  })
}

function personName(person: { name: string; surname: string | null } | null | undefined): string {
  if (!person) return '—'
  return [person.name, person.surname].filter(Boolean).join(' ')
}

function todayString(): string {
  const now = new Date()
  const month = String(now.getMonth() + 1).padStart(2, '0')
  const day = String(now.getDate()).padStart(2, '0')
  return `${now.getFullYear()}-${month}-${day}`
}

function randomKey(): string {
  if (window.crypto && 'randomUUID' in window.crypto) return window.crypto.randomUUID()
  return `pay-${Date.now()}-${Math.random().toString(16).slice(2)}`
}

function apiMessage(error: any, fallback: string): string {
  const data = error?.response?.data
  if (data?.errors) {
    const first = Object.values(data.errors)[0] as unknown
    if (Array.isArray(first) && first.length) return String(first[0])
  }
  return typeof data?.message === 'string' && data.message ? data.message : fallback
}

function statusMeta(state: PaymentStatus['state'] | string) {
  switch (state) {
    case 'ok':
      return { label: 'Ödəniş edilib', classes: 'bg-green-100 text-green-700 border-green-200', dot: 'bg-green-500' }
    case 'warning':
      return { label: 'Ödəniş yaxınlaşır', classes: 'bg-amber-100 text-amber-800 border-amber-200', dot: 'bg-amber-500' }
    case 'due':
      return { label: 'Ödəniş günü', classes: 'bg-red-100 text-red-700 border-red-200', dot: 'bg-red-500' }
    case 'overdue':
      return { label: 'Gecikib', classes: 'bg-red-100 text-red-700 border-red-200', dot: 'bg-red-500' }
    case 'disabled':
      return { label: 'Deaktiv', classes: 'bg-slate-100 text-slate-500 border-slate-200', dot: 'bg-slate-400' }
    default:
      return { label: 'Təyin edilməyib', classes: 'bg-slate-100 text-slate-500 border-slate-200', dot: 'bg-slate-400' }
  }
}

function logTypeLabel(type: string): string {
  switch (type) {
    case 'payment_5_days': return '5 gün qalmış'
    case 'payment_3_days': return '3 gün qalmış'
    case 'payment_1_day': return '1 gün qalmış'
    case 'payment_due': return 'Ödəniş günü'
    case 'payment_manual': return 'Manuel xatırlatma'
    default: return type
  }
}

function logStatusMeta(status: string) {
  switch (status) {
    case 'sent': return { label: 'Göndərilib', classes: 'bg-green-100 text-green-700' }
    case 'failed': return { label: 'Uğursuz', classes: 'bg-red-100 text-red-700' }
    case 'pending': return { label: 'Gözləyir', classes: 'bg-amber-100 text-amber-800' }
    default: return { label: 'Keçildi', classes: 'bg-slate-100 text-slate-500' }
  }
}

/* ---------------- Data loading ---------------- */

async function fetchStats() {
  statsLoading.value = true
  try {
    stats.value = (await paymentsApi.stats()).data
  } catch {
    showToast({ type: 'error', text: 'Statistika yüklənərkən xəta baş verdi' })
  } finally {
    statsLoading.value = false
  }
}

async function fetchUsers() {
  usersLoading.value = true
  try {
    const res = await paymentsApi.users({
      page: usersPage.value,
      per_page: 20,
      search: search.value || undefined,
      status: statusFilter.value === 'all' ? undefined : statusFilter.value,
      from: fromDate.value || undefined,
      to: toDate.value || undefined,
      sort: sort.value,
      direction: direction.value,
    })
    users.value = res.data.data
    usersMeta.value = res.data.meta
  } catch {
    showToast({ type: 'error', text: 'Ödəniş məlumatları yüklənərkən xəta baş verdi' })
  } finally {
    usersLoading.value = false
  }
}

async function fetchHistory() {
  historyLoading.value = true
  try {
    const res = await paymentsApi.history({
      page: historyPage.value,
      per_page: 20,
      search: historySearch.value || undefined,
      status: historyStatus.value === 'all' ? undefined : historyStatus.value,
      from: historyFrom.value || undefined,
      to: historyTo.value || undefined,
    })
    history.value = res.data.data
    historyMeta.value = res.data.meta
  } catch {
    showToast({ type: 'error', text: 'Ödəniş tarixçəsi yüklənərkən xəta baş verdi' })
  } finally {
    historyLoading.value = false
  }
}

async function fetchLogs() {
  logsLoading.value = true
  try {
    const res = await paymentsApi.notifications({
      page: logsPage.value,
      per_page: 20,
      search: logSearch.value || undefined,
      status: logStatus.value === 'all' ? undefined : logStatus.value,
      type: logType.value || undefined,
      from: logFrom.value || undefined,
      to: logTo.value || undefined,
    })
    logs.value = res.data.data
    logsMeta.value = res.data.meta
  } catch {
    showToast({ type: 'error', text: 'Bildiriş tarixçəsi yüklənərkən xəta baş verdi' })
  } finally {
    logsLoading.value = false
  }
}

async function fetchSettings() {
  settingsLoading.value = true
  try {
    settings.value = (await paymentsApi.notificationSettings()).data
  } catch {
    showToast({ type: 'error', text: 'Bildiriş ayarları yüklənərkən xəta baş verdi' })
  } finally {
    settingsLoading.value = false
  }
}

function switchTab(tab: Tab) {
  activeTab.value = tab

  if (tab === 'history' && history.value.length === 0) fetchHistory()
  if (tab === 'notifications' && logs.value.length === 0) fetchLogs()
  if (tab === 'settings') fetchSettings()
}

let searchTimer: ReturnType<typeof setTimeout>
function onSearchInput() {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(() => {
    usersPage.value = 1
    fetchUsers()
  }, 400)
}

let historySearchTimer: ReturnType<typeof setTimeout>
function onHistorySearchInput() {
  clearTimeout(historySearchTimer)
  historySearchTimer = setTimeout(() => {
    historyPage.value = 1
    fetchHistory()
  }, 400)
}

let logSearchTimer: ReturnType<typeof setTimeout>
function onLogSearchInput() {
  clearTimeout(logSearchTimer)
  logSearchTimer = setTimeout(() => {
    logsPage.value = 1
    fetchLogs()
  }, 400)
}

function resetUserFilters() {
  search.value = ''
  statusFilter.value = 'all'
  fromDate.value = ''
  toDate.value = ''
  sort.value = 'next_payment_date'
  direction.value = 'asc'
  usersPage.value = 1
  fetchUsers()
}

/* ---------------- Payment schedule assignment ---------------- */

async function fetchUnconfiguredUsers() {
  configureUsersLoading.value = true
  try {
    const response = await paymentsApi.unconfiguredUsers({
      search: configureSearch.value || undefined,
      per_page: 30,
    })
    configureUsers.value = response.data.data
  } catch {
    showToast({ type: 'error', text: 'Ödəniş təyin edilməmiş istifadəçilər yüklənə bilmədi' })
  } finally {
    configureUsersLoading.value = false
  }
}

function openConfigureForNewUser() {
  configureMode.value = 'create'
  periodNormalizedFromLegacy.value = false
  configureSelectedUser.value = null
  configureSearch.value = ''
  configureUsers.value = []
  returnToDetailUserId.value = null
  configureForm.is_active = true
  configureForm.period_days = 30
  configureForm.period_unit = 'days'
  configureForm.amount = ''
  configureForm.first_payment_date = todayString()
  configureForm.next_payment_date = todayString()
  configureOpen.value = true
  fetchUnconfiguredUsers()
}

function openConfigureForDetail() {
  if (!detail.value?.setting) return
  const current = detail.value
  configureMode.value = 'edit'
  periodNormalizedFromLegacy.value = current.setting.period_unit === 'months' && current.setting.period_days === 30
  configureSelectedUser.value = current.user
  configureSearch.value = ''
  configureUsers.value = []
  returnToDetailUserId.value = current.user.id
  configureForm.is_active = current.setting.is_active
  configureForm.period_days = periodNormalizedFromLegacy.value ? 1 : current.setting.period_days
  configureForm.period_unit = current.setting.period_unit || 'days'
  configureForm.amount = current.setting.amount
  configureForm.first_payment_date = current.setting.first_payment_date || ''
  configureForm.next_payment_date = current.setting.next_payment_date || ''
  detailOpen.value = false
  configureOpen.value = true
}

function normalizePeriodUnit() {
  // The old 30-day default must not turn into a 30-month schedule when the
  // admin switches the unit to calendar months.
  if (configureForm.period_unit === 'months' && configureForm.period_days === 30) {
    configureForm.period_days = 1
  }
}

let configureSearchTimer: ReturnType<typeof setTimeout>
function onConfigureSearchInput() {
  clearTimeout(configureSearchTimer)
  configureSearchTimer = setTimeout(fetchUnconfiguredUsers, 300)
}

async function savePaymentSchedule() {
  if (!configureSelectedUser.value) {
    showToast({ type: 'error', text: 'Əvvəlcə istifadəçi seçin' })
    return
  }

  const payload: PaymentSettingInput = {
    is_active: configureForm.is_active,
    period_days: Number(configureForm.period_days),
    period_unit: configureForm.period_unit,
    amount: Number(configureForm.amount),
    first_payment_date: configureForm.first_payment_date || null,
    next_payment_date: configureForm.next_payment_date || null,
  }

  configureSaving.value = true
  try {
    await paymentsApi.updateSetting(configureSelectedUser.value.id, payload)
    const userId = returnToDetailUserId.value
    configureOpen.value = false
    showToast({
      type: 'success',
      text: configureMode.value === 'create' ? 'Ödəniş sistemi əlavə edildi' : 'Ödəniş ayarları yeniləndi',
    })
    await Promise.all([fetchStats(), fetchUsers()])
    if (userId) openDetail(userId)
  } catch (error) {
    showToast({ type: 'error', text: apiMessage(error, 'Ödəniş ayarları yadda saxlanıla bilmədi') })
  } finally {
    configureSaving.value = false
  }
}

/* ---------------- Confirm payment ---------------- */

function openConfirm(row: PaymentUserRow) {
  confirmTarget.value = row
  const expected = Number(row.status.total_debt || row.setting.amount)
  confirmForm.amount = expected.toFixed(2)
  confirmForm.paid_at = todayString()
  confirmForm.note = ''
  confirmForm.key = randomKey()
  confirmOpen.value = true
}

async function submitConfirm() {
  if (!confirmTarget.value) return

  confirmSaving.value = true
  try {
    await paymentsApi.confirm(confirmTarget.value.user!.id, {
      amount: Number(confirmForm.amount),
      paid_at: confirmForm.paid_at,
      method: 'cash',
      note: confirmForm.note || null,
      idempotency_key: confirmForm.key,
    })

    showToast({ type: 'success', text: 'Ödəniş uğurla təsdiqləndi' })
    confirmOpen.value = false
    await Promise.all([fetchStats(), fetchUsers()])
    if (activeTab.value === 'history') fetchHistory()
    if (detailOpen.value && detail.value) openDetail(detail.value.user.id)
  } catch (error) {
    showToast({ type: 'error', text: apiMessage(error, 'Ödəniş təsdiqlənərkən xəta baş verdi') })
  } finally {
    confirmSaving.value = false
  }
}

/* ---------------- Cancel payment ---------------- */

function openCancel(payment: PaymentRecord) {
  cancelTarget.value = payment
  cancelReason.value = ''
  cancelOpen.value = true
}

async function submitCancel() {
  if (!cancelTarget.value) return
  if (!cancelReason.value.trim()) {
    showToast({ type: 'error', text: 'Ləğv səbəbini yazın' })
    return
  }

  cancelSaving.value = true
  try {
    await paymentsApi.cancel(cancelTarget.value.id, cancelReason.value.trim())
    showToast({ type: 'success', text: 'Ödəniş ləğv edildi' })
    cancelOpen.value = false
    await Promise.all([fetchStats(), fetchUsers()])
    if (activeTab.value === 'history') fetchHistory()
    if (detailOpen.value && detail.value) openDetail(detail.value.user.id)
  } catch (error) {
    showToast({ type: 'error', text: apiMessage(error, 'Ödəniş ləğv edilərkən xəta baş verdi') })
  } finally {
    cancelSaving.value = false
  }
}

/* ---------------- User detail ---------------- */

async function openDetail(userId: number) {
  detailOpen.value = true
  detailLoading.value = true
  try {
    detail.value = (await paymentsApi.userDetail(userId)).data
  } catch {
    showToast({ type: 'error', text: 'İstifadəçi ödəniş detalları yüklənərkən xəta baş verdi' })
  } finally {
    detailLoading.value = false
  }
}

function confirmFromDetail() {
  if (!detail.value || !detail.value.setting) return
  const row: PaymentUserRow = {
    id: detail.value.setting.id,
    user: detail.value.user,
    setting: detail.value.setting,
    status: detail.value.status,
    total_paid: detail.value.total_paid,
  }
  detailOpen.value = false
  openConfirm(row)
}

async function sendReminder(userId: number, name: string) {
  remindSending.value = userId
  try {
    await paymentsApi.sendReminder(userId)
    showToast({ type: 'success', text: `${name} istifadəçisinə xatırlatma göndərildi` })
    if (activeTab.value === 'notifications') fetchLogs()
  } catch (error) {
    showToast({ type: 'error', text: apiMessage(error, 'Xatırlatma göndərilə bilmədi') })
  } finally {
    remindSending.value = null
  }
}

/* ---------------- Settings ---------------- */

async function saveSettings() {
  settingsSaving.value = true
  try {
    settings.value = (await paymentsApi.updateNotificationSettings(settings.value)).data.data
    showToast({ type: 'success', text: 'Bildiriş ayarları yeniləndi' })
  } catch (error) {
    showToast({ type: 'error', text: apiMessage(error, 'Ayarlar yadda saxlanıla bilmədi') })
  } finally {
    settingsSaving.value = false
  }
}

onMounted(() => {
  fetchStats()
  fetchUsers()
  fetchSettings()
})
</script>

<template>
  <div>
    <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
      <div>
        <h1 class="text-2xl font-bold text-slate-900">Ödənişlər</h1>
        <p class="mt-1 text-sm text-slate-500">
          İstifadəçilərin ödəniş ayarları, tahsilatlar və avtomatik xatırlatmalar
        </p>
      </div>
      <button
        v-if="activeTab === 'users'"
        @click="openConfigureForNewUser"
        class="inline-flex items-center justify-center gap-2 rounded-xl bg-indigo-600 px-4 py-2.5 text-sm font-bold text-white shadow-sm hover:bg-indigo-700"
      >
        <span class="material-symbols-outlined text-lg">add</span>
        Ödəniş əlavə et
      </button>
    </div>

    <!-- Summary stats -->
    <div class="mb-6 grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
      <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
        <p class="text-xs font-semibold uppercase tracking-wider text-slate-400">Toplam tahsil edilib</p>
        <p v-if="statsLoading" class="mt-2 h-7 w-24 animate-pulse rounded bg-slate-100" />
        <p v-else class="mt-2 text-2xl font-bold text-slate-900">{{ money(stats?.total_collected) }} AZN</p>
      </div>

      <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
        <p class="text-xs font-semibold uppercase tracking-wider text-slate-400">Bu ay tahsil edilib</p>
        <p v-if="statsLoading" class="mt-2 h-7 w-24 animate-pulse rounded bg-slate-100" />
        <p v-else class="mt-2 text-2xl font-bold text-slate-900">{{ money(stats?.month_collected) }} AZN</p>
      </div>

      <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
        <p class="text-xs font-semibold uppercase tracking-wider text-slate-400">Gözlənilən toplam ödəniş</p>
        <p v-if="statsLoading" class="mt-2 h-7 w-24 animate-pulse rounded bg-slate-100" />
        <p v-else class="mt-2 text-2xl font-bold text-slate-900">{{ money(stats?.expected_total) }} AZN</p>
      </div>

      <div class="rounded-2xl border border-red-200 bg-red-50 p-4 shadow-sm">
        <p class="text-xs font-semibold uppercase tracking-wider text-red-500">Gecikmiş toplam borc</p>
        <p v-if="statsLoading" class="mt-2 h-7 w-24 animate-pulse rounded bg-red-100" />
        <p v-else class="mt-2 text-2xl font-bold text-red-700">{{ money(stats?.overdue_total) }} AZN</p>
      </div>

      <div class="rounded-2xl border border-amber-200 bg-amber-50 p-4 shadow-sm">
        <p class="text-xs font-semibold uppercase tracking-wider text-amber-700">Ödənişi yaxınlaşan</p>
        <p class="mt-2 text-2xl font-bold text-amber-800">{{ stats?.upcoming_users ?? 0 }}</p>
      </div>

      <div class="rounded-2xl border border-rose-200 bg-rose-50 p-4 shadow-sm">
        <p class="text-xs font-semibold uppercase tracking-wider text-rose-700">Ödənişi gecikən</p>
        <p class="mt-2 text-2xl font-bold text-rose-800">{{ stats?.overdue_users ?? 0 }}</p>
      </div>

      <div class="rounded-2xl border border-slate-300 bg-slate-100 p-4 shadow-sm">
        <p class="text-xs font-semibold uppercase tracking-wider text-slate-600">Erişimi kısıtlanan</p>
        <p class="mt-2 text-2xl font-bold text-slate-800">{{ stats?.restricted_users ?? 0 }}</p>
      </div>
    </div>

    <!-- Tabs -->
    <div class="mb-6 flex flex-wrap items-center gap-2 border-b border-slate-200 pb-3">
      <button
        v-for="tab in tabs"
        :key="tab.key"
        @click="switchTab(tab.key)"
        :class="[
          'rounded-xl px-4 py-2 text-xs font-bold uppercase tracking-wider transition-all',
          activeTab === tab.key
            ? 'bg-indigo-600 text-white shadow-md shadow-indigo-200'
            : 'bg-white text-slate-600 border border-slate-200 hover:bg-slate-50',
        ]"
      >
        {{ tab.label }}
      </button>
    </div>

    <!-- Users tab -->
    <div v-if="activeTab === 'users'">
      <div class="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-5">
        <div class="relative lg:col-span-2">
          <input
            v-model="search"
            @input="onSearchInput"
            type="text"
            placeholder="Ad, e-poçt və ya telefon..."
            class="w-full rounded-xl border border-slate-200 bg-white py-2.5 pl-10 pr-4 text-sm font-medium text-slate-800 shadow-sm focus:border-indigo-500 focus:outline-none focus:ring-1 focus:ring-indigo-500"
          />
          <svg class="absolute left-3.5 top-3 h-4 w-4 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
          </svg>
        </div>

        <select
          v-model="statusFilter"
          @change="usersPage = 1; fetchUsers()"
          class="rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm font-medium text-slate-700 shadow-sm focus:border-indigo-500 focus:outline-none focus:ring-1 focus:ring-indigo-500"
        >
          <option v-for="option in statusOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
        </select>

        <select
          v-model="sortValue"
          class="rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm font-medium text-slate-700 shadow-sm focus:border-indigo-500 focus:outline-none focus:ring-1 focus:ring-indigo-500"
        >
          <option v-for="option in sortOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
        </select>

        <button
          @click="resetUserFilters"
          class="rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-xs font-bold uppercase tracking-wider text-slate-600 shadow-sm hover:bg-slate-50"
        >
          Sıfırla
        </button>

        <div class="flex items-center gap-2 lg:col-span-2">
          <input
            v-model="fromDate"
            @change="usersPage = 1; fetchUsers()"
            type="date"
            class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm text-slate-700 shadow-sm focus:border-indigo-500 focus:outline-none"
          />
          <span class="text-xs font-semibold text-slate-400">—</span>
          <input
            v-model="toDate"
            @change="usersPage = 1; fetchUsers()"
            type="date"
            class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm text-slate-700 shadow-sm focus:border-indigo-500 focus:outline-none"
          />
        </div>
      </div>

      <div v-if="usersLoading" class="flex items-center justify-center rounded-2xl border border-slate-200 bg-white py-20 shadow-sm">
        <div class="h-8 w-8 animate-spin rounded-full border-4 border-indigo-600 border-t-transparent" />
      </div>

      <div v-else-if="users.length === 0" class="rounded-2xl border border-slate-200 bg-white py-16 text-center shadow-sm">
        <div class="mx-auto mb-4 flex h-14 w-14 items-center justify-center rounded-2xl bg-indigo-50">
          <svg class="h-7 w-7 text-indigo-500" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M3 10h18M7 15h4m-8 4h18a1 1 0 001-1V6a1 1 0 00-1-1H3a1 1 0 00-1 1v12a1 1 0 001 1z" />
          </svg>
        </div>
        <h3 class="text-lg font-semibold text-slate-900">Ödəniş məlumatı tapılmadı</h3>
        <p class="mt-1 text-sm text-slate-500">Seçilmiş meyarlara uyğun istifadəçi yoxdur.</p>
      </div>

      <div v-else class="overflow-x-auto rounded-2xl border border-slate-200 bg-white shadow-sm">
        <table class="w-full min-w-[1100px]">
          <thead>
            <tr class="border-b border-slate-100 bg-slate-50">
              <th class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider text-slate-500">İstifadəçi</th>
              <th class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider text-slate-500">Period</th>
              <th class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider text-slate-500">Məbləğ</th>
              <th class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider text-slate-500">Son ödəniş</th>
              <th class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider text-slate-500">Növbəti ödəniş</th>
              <th class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider text-slate-500">Qalan gün</th>
              <th class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider text-slate-500">Gecikmə</th>
              <th class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider text-slate-500">Status</th>
              <th class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider text-slate-500">Toplam ödəniş</th>
              <th class="px-4 py-3.5 text-right text-xs font-bold uppercase tracking-wider text-slate-500">Əməliyyat</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="row in users" :key="row.id" class="transition-colors hover:bg-slate-50">
              <td class="px-4 py-3.5">
                <div class="flex items-center gap-3">
                  <div class="flex h-9 w-9 shrink-0 items-center justify-center overflow-hidden rounded-full border border-indigo-200 bg-indigo-100 text-xs font-bold text-indigo-700">
                    <img v-if="row.user?.avatar && (row.user.avatar.includes('/') || row.user.avatar.includes('http'))" :src="row.user.avatar" class="h-full w-full object-cover" />
                    <span v-else>{{ (row.user?.name?.charAt(0) || '?').toUpperCase() }}</span>
                  </div>
                  <div>
                    <button @click="openDetail(row.user!.id)" class="block text-sm font-semibold text-slate-900 hover:text-indigo-600">
                      {{ personName(row.user) }}
                    </button>
                    <span class="text-xs text-slate-400">{{ row.user?.email }}</span>
                  </div>
                </div>
              </td>
              <td class="whitespace-nowrap px-4 py-3.5 text-sm text-slate-600">{{ row.setting.period_days }} {{ row.setting.period_unit === 'months' ? 'ay' : 'gün' }}</td>
              <td class="whitespace-nowrap px-4 py-3.5 text-sm font-semibold text-slate-800">{{ money(row.setting.amount) }} AZN</td>
              <td class="whitespace-nowrap px-4 py-3.5 text-sm text-slate-600">{{ formatDate(row.setting.last_payment_date) }}</td>
              <td class="whitespace-nowrap px-4 py-3.5 text-sm text-slate-600">{{ formatDate(row.setting.next_payment_date) }}</td>
              <td class="whitespace-nowrap px-4 py-3.5 text-sm font-semibold" :class="row.status.days_left !== null && row.status.days_left <= 5 ? 'text-amber-700' : 'text-slate-700'">
                {{ row.status.days_left === null ? '—' : (row.status.days_left >= 0 ? `${row.status.days_left} gün` : '—') }}
              </td>
              <td class="whitespace-nowrap px-4 py-3.5 text-sm font-semibold" :class="row.status.overdue_days > 0 ? 'text-red-600' : 'text-slate-400'">
                {{ row.status.overdue_days > 0 ? `${row.status.overdue_days} gün` : '—' }}
              </td>
              <td class="whitespace-nowrap px-4 py-3.5">
                <span :class="['inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-xs font-semibold', statusMeta(row.status.state).classes]">
                  <span :class="['h-1.5 w-1.5 rounded-full', statusMeta(row.status.state).dot]" />
                  {{ statusMeta(row.status.state).label }}
                </span>
              </td>
              <td class="whitespace-nowrap px-4 py-3.5 text-sm font-semibold text-slate-800">{{ money(row.total_paid) }} AZN</td>
              <td class="whitespace-nowrap px-4 py-3.5 text-right">
                <div class="flex items-center justify-end gap-1">
                  <button
                    @click="openConfirm(row)"
                    :disabled="!row.setting.is_active"
                    class="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-bold text-white shadow-sm hover:bg-indigo-700 disabled:cursor-not-allowed disabled:opacity-40"
                  >
                    Təsdiqlə
                  </button>
                  <button
                    @click="sendReminder(row.user!.id, personName(row.user))"
                    :disabled="remindSending === row.user!.id || !row.setting.is_active"
                    class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-bold text-slate-600 hover:bg-slate-50 disabled:opacity-40"
                  >
                    Xatırlat
                  </button>
                  <button
                    @click="openDetail(row.user!.id)"
                    class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-bold text-slate-600 hover:bg-slate-50"
                  >
                    Detallar
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
        <Pagination v-if="usersMeta" :meta="usersMeta" @page-change="(p: number) => { usersPage = p; fetchUsers() }" />
      </div>
    </div>

    <!-- History tab -->
    <div v-else-if="activeTab === 'history'">
      <div class="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <div class="relative">
          <input
            v-model="historySearch"
            @input="onHistorySearchInput"
            type="text"
            placeholder="İstifadəçi axtar..."
            class="w-full rounded-xl border border-slate-200 bg-white py-2.5 pl-10 pr-4 text-sm shadow-sm focus:border-indigo-500 focus:outline-none"
          />
          <svg class="absolute left-3.5 top-3 h-4 w-4 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
          </svg>
        </div>
        <select v-model="historyStatus" @change="historyPage = 1; fetchHistory()" class="rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm shadow-sm focus:border-indigo-500 focus:outline-none">
          <option value="all">Bütün ödənişlər</option>
          <option value="confirmed">Təsdiqlənmiş</option>
          <option value="cancelled">Ləğv edilmiş</option>
        </select>
        <input v-model="historyFrom" @change="historyPage = 1; fetchHistory()" type="date" class="rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm shadow-sm focus:border-indigo-500 focus:outline-none" />
        <input v-model="historyTo" @change="historyPage = 1; fetchHistory()" type="date" class="rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm shadow-sm focus:border-indigo-500 focus:outline-none" />
      </div>

      <div v-if="historyLoading" class="flex items-center justify-center rounded-2xl border border-slate-200 bg-white py-20 shadow-sm">
        <div class="h-8 w-8 animate-spin rounded-full border-4 border-indigo-600 border-t-transparent" />
      </div>

      <div v-else-if="history.length === 0" class="rounded-2xl border border-slate-200 bg-white py-16 text-center shadow-sm">
        <p class="text-sm text-slate-500">Ödəniş tarixçəsi boşdur.</p>
      </div>

      <div v-else class="overflow-x-auto rounded-2xl border border-slate-200 bg-white shadow-sm">
        <table class="w-full min-w-[950px]">
          <thead>
            <tr class="border-b border-slate-100 bg-slate-50">
              <th class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider text-slate-500">İstifadəçi</th>
              <th class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider text-slate-500">Tahsil edilən</th>
              <th class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider text-slate-500">Gözlənilən</th>
              <th class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider text-slate-500">Ödəniş tarixi</th>
              <th class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider text-slate-500">Üsul</th>
              <th class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider text-slate-500">Təsdiqləyən</th>
              <th class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider text-slate-500">Status</th>
              <th class="px-4 py-3.5 text-right text-xs font-bold uppercase tracking-wider text-slate-500">Əməliyyat</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="payment in history" :key="payment.id" class="hover:bg-slate-50">
              <td class="px-4 py-3.5">
                <span class="block text-sm font-semibold text-slate-900">{{ personName(payment.user) }}</span>
                <span class="text-xs text-slate-400">{{ payment.user?.email }}</span>
              </td>
              <td class="whitespace-nowrap px-4 py-3.5 text-sm font-semibold text-slate-800">{{ money(payment.amount) }} AZN</td>
              <td class="whitespace-nowrap px-4 py-3.5 text-sm text-slate-500">{{ money(payment.expected_amount) }} AZN</td>
              <td class="whitespace-nowrap px-4 py-3.5 text-sm text-slate-600">{{ formatDate(payment.paid_at) }}</td>
              <td class="whitespace-nowrap px-4 py-3.5 text-sm text-slate-600">{{ payment.method === 'cash' ? 'Nağd' : payment.method }}</td>
              <td class="whitespace-nowrap px-4 py-3.5 text-sm text-slate-600">{{ payment.confirmed_by || '—' }}</td>
              <td class="whitespace-nowrap px-4 py-3.5">
                <span v-if="payment.status === 'confirmed'" class="rounded-full bg-green-100 px-2.5 py-1 text-xs font-semibold text-green-700">Təsdiqlənib</span>
                <span v-else class="rounded-full bg-red-100 px-2.5 py-1 text-xs font-semibold text-red-700">Ləğv edilib</span>
              </td>
              <td class="whitespace-nowrap px-4 py-3.5 text-right">
                <button
                  v-if="payment.status === 'confirmed'"
                  @click="openCancel(payment)"
                  class="rounded-lg border border-red-200 px-3 py-1.5 text-xs font-bold text-red-600 hover:bg-red-50"
                >
                  Ləğv et
                </button>
                <span v-else class="text-xs text-slate-400">{{ payment.cancel_reason || '—' }}</span>
              </td>
            </tr>
          </tbody>
        </table>
        <Pagination v-if="historyMeta" :meta="historyMeta" @page-change="(p: number) => { historyPage = p; fetchHistory() }" />
      </div>
    </div>

    <!-- Notifications tab -->
    <div v-else-if="activeTab === 'notifications'">
      <div class="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-5">
        <div class="relative lg:col-span-2">
          <input
            v-model="logSearch"
            @input="onLogSearchInput"
            type="text"
            placeholder="İstifadəçi axtar..."
            class="w-full rounded-xl border border-slate-200 bg-white py-2.5 pl-10 pr-4 text-sm shadow-sm focus:border-indigo-500 focus:outline-none"
          />
          <svg class="absolute left-3.5 top-3 h-4 w-4 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
          </svg>
        </div>
        <select v-model="logStatus" @change="logsPage = 1; fetchLogs()" class="rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm shadow-sm focus:border-indigo-500 focus:outline-none">
          <option value="all">Bütün statuslar</option>
          <option value="sent">Göndərilib</option>
          <option value="failed">Uğursuz</option>
          <option value="pending">Gözləyir</option>
          <option value="skipped">Keçildi</option>
        </select>
        <select v-model="logType" @change="logsPage = 1; fetchLogs()" class="rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm shadow-sm focus:border-indigo-500 focus:outline-none">
          <option value="">Bütün növlər</option>
          <option value="payment_5_days">5 gün qalmış</option>
          <option value="payment_3_days">3 gün qalmış</option>
          <option value="payment_1_day">1 gün qalmış</option>
          <option value="payment_due">Ödəniş günü</option>
          <option value="payment_manual">Manuel</option>
        </select>
        <div class="flex items-center gap-2">
          <input v-model="logFrom" @change="logsPage = 1; fetchLogs()" type="date" class="w-full rounded-xl border border-slate-200 bg-white px-2 py-2.5 text-sm shadow-sm focus:border-indigo-500 focus:outline-none" />
          <input v-model="logTo" @change="logsPage = 1; fetchLogs()" type="date" class="w-full rounded-xl border border-slate-200 bg-white px-2 py-2.5 text-sm shadow-sm focus:border-indigo-500 focus:outline-none" />
        </div>
      </div>

      <div v-if="logsLoading" class="flex items-center justify-center rounded-2xl border border-slate-200 bg-white py-20 shadow-sm">
        <div class="h-8 w-8 animate-spin rounded-full border-4 border-indigo-600 border-t-transparent" />
      </div>

      <div v-else-if="logs.length === 0" class="rounded-2xl border border-slate-200 bg-white py-16 text-center shadow-sm">
        <p class="text-sm text-slate-500">Bildiriş tarixçəsi boşdur.</p>
      </div>

      <div v-else class="overflow-x-auto rounded-2xl border border-slate-200 bg-white shadow-sm">
        <table class="w-full min-w-[1000px]">
          <thead>
            <tr class="border-b border-slate-100 bg-slate-50">
              <th class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider text-slate-500">İstifadəçi</th>
              <th class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider text-slate-500">Period</th>
              <th class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider text-slate-500">Növ</th>
              <th class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider text-slate-500">Başlıq / mətn</th>
              <th class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider text-slate-500">Göndərim</th>
              <th class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider text-slate-500">Status</th>
              <th class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider text-slate-500">Mənbə</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="log in logs" :key="log.id" class="hover:bg-slate-50">
              <td class="px-4 py-3.5">
                <span class="block text-sm font-semibold text-slate-900">{{ personName(log.user) }}</span>
                <span class="text-xs text-slate-400">{{ log.user?.email }}</span>
              </td>
              <td class="whitespace-nowrap px-4 py-3.5 text-sm text-slate-600">{{ log.period ? formatDate(log.period.due_date) : '—' }}</td>
              <td class="whitespace-nowrap px-4 py-3.5 text-sm text-slate-600">{{ logTypeLabel(log.type) }}</td>
              <td class="max-w-[280px] px-4 py-3.5">
                <span class="block text-sm font-semibold text-slate-800">{{ log.title }}</span>
                <span class="block truncate text-xs text-slate-500" :title="log.body || ''">{{ log.body }}</span>
                <span v-if="log.error" class="mt-1 block text-xs text-red-500">{{ log.error }}</span>
              </td>
              <td class="whitespace-nowrap px-4 py-3.5 text-sm text-slate-600">{{ formatDateTime(log.sent_at || log.created_at) }}</td>
              <td class="whitespace-nowrap px-4 py-3.5">
                <span :class="['rounded-full px-2.5 py-1 text-xs font-semibold', logStatusMeta(log.status).classes]">
                  {{ logStatusMeta(log.status).label }}
                </span>
              </td>
              <td class="whitespace-nowrap px-4 py-3.5 text-sm text-slate-600">{{ log.is_manual ? 'Manuel' : 'Avtomatik' }}</td>
            </tr>
          </tbody>
        </table>
        <Pagination v-if="logsMeta" :meta="logsMeta" @page-change="(p: number) => { logsPage = p; fetchLogs() }" />
      </div>
    </div>

    <!-- Settings tab -->
    <div v-else class="max-w-2xl">
      <div class="rounded-2xl border border-slate-200 bg-white shadow-sm">
        <div class="border-b border-slate-100 px-6 py-4">
          <h2 class="text-base font-bold text-slate-900">Avtomatik ödəniş bildirişləri</h2>
          <p class="mt-1 text-sm text-slate-500">Bildirişlər Bakı saatı ilə seçilmiş saatda göndərilir.</p>
        </div>

        <div v-if="settingsLoading" class="flex items-center justify-center py-16">
          <div class="h-8 w-8 animate-spin rounded-full border-4 border-indigo-600 border-t-transparent" />
        </div>

        <div v-else class="space-y-4 px-6 py-5">
          <label class="flex items-center justify-between gap-4 rounded-xl border border-slate-200 px-4 py-3">
            <span>
              <span class="block text-sm font-semibold text-slate-800">Otomatik bildirişlər</span>
              <span class="block text-xs text-slate-500">Ümumi açma / bağlama açarı</span>
            </span>
            <input v-model="settings.payment_notifications_enabled" type="checkbox" class="h-5 w-5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
          </label>

          <div>
            <label class="mb-1.5 block text-sm font-semibold text-slate-700">Göndərim saatı (Bakı)</label>
            <input v-model="settings.payment_notification_time" type="time" class="w-40 rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm shadow-sm focus:border-indigo-500 focus:outline-none" />
          </div>

          <div class="space-y-2 rounded-xl border border-slate-200 p-4">
            <label class="flex items-center justify-between gap-4 py-1">
              <span class="text-sm font-medium text-slate-700">5 gün qalmış xatırlatma</span>
              <input v-model="settings.payment_notify_5_days" type="checkbox" class="h-5 w-5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
            </label>
            <label class="flex items-center justify-between gap-4 py-1">
              <span class="text-sm font-medium text-slate-700">3 gün qalmış xatırlatma</span>
              <input v-model="settings.payment_notify_3_days" type="checkbox" class="h-5 w-5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
            </label>
            <label class="flex items-center justify-between gap-4 py-1">
              <span class="text-sm font-medium text-slate-700">1 gün qalmış xatırlatma</span>
              <input v-model="settings.payment_notify_1_day" type="checkbox" class="h-5 w-5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
            </label>
            <label class="flex items-center justify-between gap-4 py-1">
              <span class="text-sm font-medium text-slate-700">Ödəniş günü bildirişi</span>
              <input v-model="settings.payment_notify_due" type="checkbox" class="h-5 w-5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
            </label>
          </div>

          <button
            @click="saveSettings"
            :disabled="settingsSaving"
            class="rounded-xl bg-indigo-600 px-5 py-2.5 text-sm font-bold text-white shadow-sm hover:bg-indigo-700 disabled:opacity-50"
          >
            {{ settingsSaving ? 'Yadda saxlanılır...' : 'Ayarları yadda saxla' }}
          </button>
        </div>
      </div>

      <div class="mt-4 rounded-2xl border border-slate-200 bg-slate-50 px-5 py-4">
        <p class="text-xs leading-relaxed text-slate-500">
          Bildirişlər mövcud Web Push infrastrukturu ilə göndərilir. Brauzerdə bildiriş icazəsi
          olmayan istifadəçilər üçün sayt daxili ödəniş modalları işləməyə davam edir.
        </p>
      </div>
    </div>

    <!-- Assign or edit a payment schedule -->
    <Modal
      :open="configureOpen"
      :title="configureMode === 'create' ? 'İstifadəçiyə ödəniş əlavə et' : 'Ödəniş ayarlarını dəyiş'"
      size="lg"
      @close="configureOpen = false"
    >
      <div class="space-y-5">
        <div v-if="configureMode === 'create' && !configureSelectedUser" class="space-y-3">
          <label class="block text-sm font-semibold text-slate-700">Ödəniş təyin ediləcək istifadəçi</label>
          <div class="relative">
            <input
              v-model="configureSearch"
              @input="onConfigureSearchInput"
              type="search"
              placeholder="Ad, e-poçt və ya telefonla axtar..."
              class="w-full rounded-xl border border-slate-200 py-2.5 pl-10 pr-4 text-sm focus:border-indigo-500 focus:outline-none"
            />
            <svg class="absolute left-3.5 top-3 h-4 w-4 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
            </svg>
          </div>

          <div class="max-h-52 overflow-y-auto rounded-xl border border-slate-200">
            <div v-if="configureUsersLoading" class="px-4 py-8 text-center text-sm text-slate-500">Yüklənir...</div>
            <div v-else-if="configureUsers.length === 0" class="px-4 py-8 text-center text-sm text-slate-500">
              Ödəniş təyin edilməmiş istifadəçi tapılmadı.
            </div>
            <button
              v-for="person in configureUsers"
              :key="person.id"
              type="button"
              @click="configureSelectedUser = person"
              class="flex w-full items-center justify-between border-b border-slate-100 px-4 py-3 text-left last:border-0 hover:bg-indigo-50"
            >
              <span>
                <span class="block text-sm font-semibold text-slate-800">{{ personName(person) }}</span>
                <span class="block text-xs text-slate-500">{{ person.email }} · {{ person.phone }}</span>
              </span>
              <span class="text-xs font-bold text-indigo-600">Seç</span>
            </button>
          </div>
        </div>

        <div v-if="configureSelectedUser" class="flex items-center justify-between rounded-xl bg-slate-50 px-4 py-3">
          <div>
            <p class="text-sm font-bold text-slate-900">{{ personName(configureSelectedUser) }}</p>
            <p class="text-xs text-slate-500">{{ configureSelectedUser.email }} · {{ configureSelectedUser.phone }}</p>
          </div>
          <button
            v-if="configureMode === 'create'"
            @click="configureSelectedUser = null"
            class="text-xs font-semibold text-indigo-600 hover:text-indigo-800"
          >
            Dəyiş
          </button>
        </div>

        <div v-if="configureSelectedUser" class="space-y-4">
          <label class="flex items-center justify-between rounded-xl border border-slate-200 px-4 py-3">
            <span class="text-sm font-semibold text-slate-700">Ödəniş sistemi aktivdir</span>
            <input v-model="configureForm.is_active" type="checkbox" class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
          </label>

          <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div>
              <label class="mb-1.5 block text-sm font-semibold text-slate-700">Ödəniş intervalı</label>
              <div class="flex gap-2">
                <input v-model.number="configureForm.period_days" type="number" min="1" max="366" class="min-w-0 flex-1 rounded-xl border border-slate-200 px-3 py-2.5 text-sm focus:border-indigo-500 focus:outline-none" />
                <select v-model="configureForm.period_unit" @change="normalizePeriodUnit" class="rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm focus:border-indigo-500 focus:outline-none">
                  <option value="days">Gün</option>
                  <option value="months">Ay</option>
                </select>
              </div>
              <p class="mt-1.5 text-xs text-slate-500">Ay seçildikdə 30 günlük interval avtomatik 1 aya çevrilir.</p>
            </div>
            <div>
              <label class="mb-1.5 block text-sm font-semibold text-slate-700">Məbləğ (AZN)</label>
              <input v-model="configureForm.amount" type="number" min="0.01" step="0.01" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm focus:border-indigo-500 focus:outline-none" />
            </div>
            <div>
              <label class="mb-1.5 block text-sm font-semibold text-slate-700">İlk ödəniş tarixi</label>
              <input v-model="configureForm.first_payment_date" type="date" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm focus:border-indigo-500 focus:outline-none" />
            </div>
            <div>
              <label class="mb-1.5 block text-sm font-semibold text-slate-700">Növbəti ödəniş tarixi</label>
              <input v-model="configureForm.next_payment_date" type="date" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm focus:border-indigo-500 focus:outline-none" />
            </div>
          </div>

          <div v-if="periodNormalizedFromLegacy" class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
            Əvvəlki 30 aylıq interval 1 aya düzəldildi. Yeni aylıq ödəniş tarixlərini tətbiq etmək üçün dəyişiklikləri yadda saxlayın.
          </div>

          <div class="flex justify-end gap-2 border-t border-slate-100 pt-4">
            <button @click="configureOpen = false" class="rounded-xl border border-slate-200 px-4 py-2.5 text-sm font-semibold text-slate-600 hover:bg-slate-50">Bağla</button>
            <button @click="savePaymentSchedule" :disabled="configureSaving" class="rounded-xl bg-indigo-600 px-5 py-2.5 text-sm font-bold text-white shadow-sm hover:bg-indigo-700 disabled:opacity-50">
              {{ configureSaving ? 'Yadda saxlanılır...' : (configureMode === 'create' ? 'Ödəniş əlavə et' : 'Dəyişiklikləri saxla') }}
            </button>
          </div>
        </div>
      </div>
    </Modal>

    <!-- Confirm payment modal -->
    <Modal :open="confirmOpen" title="Ödənişi təsdiqlə" size="md" @close="confirmOpen = false">
      <div v-if="confirmTarget" class="space-y-4">
        <div class="rounded-xl bg-slate-50 px-4 py-3">
          <p class="text-sm font-semibold text-slate-900">{{ personName(confirmTarget.user) }}</p>
          <p class="text-xs text-slate-500">{{ confirmTarget.user?.email }} · {{ confirmTarget.user?.phone }}</p>
        </div>

        <div class="grid grid-cols-2 gap-3">
          <div class="rounded-xl border border-slate-200 px-3 py-2">
            <p class="text-xs font-semibold uppercase tracking-wider text-slate-400">Gözlənilən məbləğ</p>
            <p class="mt-1 text-base font-bold text-slate-900">{{ money(confirmTarget.status.total_debt || confirmTarget.setting.amount) }} AZN</p>
          </div>
          <div class="rounded-xl border border-slate-200 px-3 py-2">
            <p class="text-xs font-semibold uppercase tracking-wider text-slate-400">Ödəniş üsulu</p>
            <p class="mt-1 text-base font-bold text-slate-900">Nağd</p>
          </div>
        </div>

        <div>
          <label class="mb-1.5 block text-sm font-semibold text-slate-700">Tahsil edilən məbləğ (AZN)</label>
          <input v-model="confirmForm.amount" type="number" step="0.01" min="0.01" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm shadow-sm focus:border-indigo-500 focus:outline-none" />
        </div>

        <div>
          <label class="mb-1.5 block text-sm font-semibold text-slate-700">Ödəniş tarixi</label>
          <input v-model="confirmForm.paid_at" type="date" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm shadow-sm focus:border-indigo-500 focus:outline-none" />
        </div>

        <div>
          <label class="mb-1.5 block text-sm font-semibold text-slate-700">Qeyd (istəyə bağlı)</label>
          <textarea v-model="confirmForm.note" rows="2" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm shadow-sm focus:border-indigo-500 focus:outline-none" placeholder="Məsələn: nağd qəbz №..." />
        </div>

        <div class="flex justify-end gap-2 border-t border-slate-100 pt-4">
          <button @click="confirmOpen = false" class="rounded-xl border border-slate-200 px-4 py-2.5 text-sm font-semibold text-slate-600 hover:bg-slate-50">Ləğv et</button>
          <button @click="submitConfirm" :disabled="confirmSaving" class="rounded-xl bg-indigo-600 px-5 py-2.5 text-sm font-bold text-white shadow-sm hover:bg-indigo-700 disabled:opacity-50">
            {{ confirmSaving ? 'Yadda saxlanılır...' : 'Təsdiqlə' }}
          </button>
        </div>
      </div>
    </Modal>

    <!-- Cancel payment modal -->
    <Modal :open="cancelOpen" title="Ödənişi ləğv et" size="md" @close="cancelOpen = false">
      <div v-if="cancelTarget" class="space-y-4">
        <p class="text-sm text-slate-600">
          <strong>{{ personName(cancelTarget.user) }}</strong> üçün
          <strong>{{ money(cancelTarget.amount) }} AZN</strong> məbləğində ödəniş ləğv ediləcək.
          Bağlanmış borclar yenidən açıq borc kimi bərpa olunacaq.
        </p>

        <div>
          <label class="mb-1.5 block text-sm font-semibold text-slate-700">Ləğv səbəbi</label>
          <textarea v-model="cancelReason" rows="3" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm shadow-sm focus:border-indigo-500 focus:outline-none" placeholder="Səbəbi yazın..." />
        </div>

        <div class="flex justify-end gap-2 border-t border-slate-100 pt-4">
          <button @click="cancelOpen = false" class="rounded-xl border border-slate-200 px-4 py-2.5 text-sm font-semibold text-slate-600 hover:bg-slate-50">Bağla</button>
          <button @click="submitCancel" :disabled="cancelSaving" class="rounded-xl bg-red-600 px-5 py-2.5 text-sm font-bold text-white shadow-sm hover:bg-red-700 disabled:opacity-50">
            {{ cancelSaving ? 'Ləğv edilir...' : 'Ləğv et' }}
          </button>
        </div>
      </div>
    </Modal>

    <!-- User payment detail modal -->
    <Modal :open="detailOpen" title="Ödəniş tarixçəsi" size="xl" @close="detailOpen = false">
      <div v-if="detailLoading" class="flex items-center justify-center py-16">
        <div class="h-8 w-8 animate-spin rounded-full border-4 border-indigo-600 border-t-transparent" />
      </div>

      <div v-else-if="detail" class="space-y-5">
        <div class="flex flex-col gap-3 rounded-xl bg-slate-50 px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
          <div>
            <p class="text-sm font-bold text-slate-900">{{ personName(detail.user) }}</p>
            <p class="text-xs text-slate-500">{{ detail.user.email }} · {{ detail.user.phone }}</p>
          </div>
          <div class="flex flex-wrap items-center gap-2">
            <span :class="['inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-xs font-semibold', statusMeta(detail.status.state).classes]">
              {{ statusMeta(detail.status.state).label }}
            </span>
            <button
              v-if="detail.setting"
              @click="openConfigureForDetail"
              class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-bold text-slate-600 hover:bg-slate-50"
            >
              Ayarları dəyiş
            </button>
            <button
              v-if="detail.setting?.is_active"
              @click="confirmFromDetail"
              class="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-bold text-white hover:bg-indigo-700"
            >
              Ödənişi təsdiqlə
            </button>
            <button
              @click="sendReminder(detail.user.id, personName(detail.user))"
              :disabled="!detail.setting?.is_active"
              class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-bold text-slate-600 hover:bg-slate-50 disabled:opacity-40"
            >
              Xatırlat
            </button>
          </div>
        </div>

        <div v-if="!detail.setting" class="rounded-xl border border-slate-200 px-4 py-6 text-center text-sm text-slate-500">
          Bu istifadəçi üçün ödəniş sistemi təyin edilməyib.
        </div>

        <template v-else>
          <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <div class="rounded-xl border border-slate-200 px-3 py-2">
              <p class="text-xs font-semibold uppercase tracking-wider text-slate-400">Period</p>
              <p class="mt-1 text-sm font-bold text-slate-900">Hər {{ detail.setting.period_days }} {{ detail.setting.period_unit === 'months' ? 'ay' : 'gün' }}</p>
            </div>
            <div class="rounded-xl border border-slate-200 px-3 py-2">
              <p class="text-xs font-semibold uppercase tracking-wider text-slate-400">Məbləğ</p>
              <p class="mt-1 text-sm font-bold text-slate-900">{{ money(detail.setting.amount) }} AZN</p>
            </div>
            <div class="rounded-xl border border-slate-200 px-3 py-2">
              <p class="text-xs font-semibold uppercase tracking-wider text-slate-400">Növbəti ödəniş</p>
              <p class="mt-1 text-sm font-bold text-slate-900">{{ formatDate(detail.setting.next_payment_date) }}</p>
            </div>
            <div class="rounded-xl border border-slate-200 px-3 py-2">
              <p class="text-xs font-semibold uppercase tracking-wider text-slate-400">Toplam ödəniş</p>
              <p class="mt-1 text-sm font-bold text-slate-900">{{ money(detail.total_paid) }} AZN</p>
            </div>
          </div>

          <div>
            <h3 class="mb-2 text-sm font-bold text-slate-900">Ödəniş dövrləri</h3>
            <div v-if="detail.periods.length === 0" class="rounded-xl border border-slate-200 px-4 py-6 text-center text-sm text-slate-500">
              Dövr məlumatı yoxdur.
            </div>
            <div v-else class="max-h-56 overflow-y-auto rounded-xl border border-slate-200">
              <table class="w-full">
                <thead class="sticky top-0 bg-slate-50">
                  <tr>
                    <th class="px-3 py-2 text-left text-xs font-bold uppercase tracking-wider text-slate-500">Tarix</th>
                    <th class="px-3 py-2 text-left text-xs font-bold uppercase tracking-wider text-slate-500">Məbləğ</th>
                    <th class="px-3 py-2 text-left text-xs font-bold uppercase tracking-wider text-slate-500">Status</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                  <tr v-for="period in detail.periods" :key="period.id">
                    <td class="px-3 py-2 text-sm text-slate-700">{{ formatDate(period.due_date) }}</td>
                    <td class="px-3 py-2 text-sm font-semibold text-slate-800">{{ money(period.amount) }} AZN</td>
                    <td class="px-3 py-2">
                      <span v-if="period.status === 'paid'" class="rounded-full bg-green-100 px-2 py-0.5 text-xs font-semibold text-green-700">Ödənilib</span>
                      <span v-else-if="period.is_overdue" class="rounded-full bg-red-100 px-2 py-0.5 text-xs font-semibold text-red-700">Gecikib</span>
                      <span v-else class="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-semibold text-slate-500">Gözləyir</span>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>

          <div>
            <h3 class="mb-2 text-sm font-bold text-slate-900">Ödəniş tarixçəsi</h3>
            <div v-if="detail.payments.length === 0" class="rounded-xl border border-slate-200 px-4 py-6 text-center text-sm text-slate-500">
              Hələ ödəniş qeydə alınmayıb.
            </div>
            <div v-else class="max-h-64 overflow-y-auto rounded-xl border border-slate-200">
              <table class="w-full">
                <thead class="sticky top-0 bg-slate-50">
                  <tr>
                    <th class="px-3 py-2 text-left text-xs font-bold uppercase tracking-wider text-slate-500">Tarix</th>
                    <th class="px-3 py-2 text-left text-xs font-bold uppercase tracking-wider text-slate-500">Məbləğ</th>
                    <th class="px-3 py-2 text-left text-xs font-bold uppercase tracking-wider text-slate-500">Təsdiqləyən</th>
                    <th class="px-3 py-2 text-left text-xs font-bold uppercase tracking-wider text-slate-500">Status</th>
                    <th class="px-3 py-2 text-right text-xs font-bold uppercase tracking-wider text-slate-500" />
                  </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                  <tr v-for="payment in detail.payments" :key="payment.id">
                    <td class="px-3 py-2 text-sm text-slate-700">{{ formatDate(payment.paid_at) }}</td>
                    <td class="px-3 py-2 text-sm font-semibold text-slate-800">{{ money(payment.amount) }} AZN</td>
                    <td class="px-3 py-2 text-sm text-slate-600">{{ payment.confirmed_by || '—' }}</td>
                    <td class="px-3 py-2">
                      <span v-if="payment.status === 'confirmed'" class="rounded-full bg-green-100 px-2 py-0.5 text-xs font-semibold text-green-700">Təsdiqlənib</span>
                      <span v-else class="rounded-full bg-red-100 px-2 py-0.5 text-xs font-semibold text-red-700">Ləğv edilib</span>
                    </td>
                    <td class="px-3 py-2 text-right">
                      <button
                        v-if="payment.status === 'confirmed'"
                        @click="openCancel(payment)"
                        class="rounded-lg border border-red-200 px-2 py-1 text-xs font-bold text-red-600 hover:bg-red-50"
                      >
                        Ləğv et
                      </button>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>

          <p v-if="detail.setting.first_payment_date" class="text-xs text-slate-400">
            İlk ödəniş tarixi: {{ formatDate(detail.setting.first_payment_date) }} ·
            Son ödəniş tarixi: {{ formatDate(detail.setting.last_payment_date) }}
          </p>
        </template>
      </div>
    </Modal>

    <Toast />
  </div>
</template>
