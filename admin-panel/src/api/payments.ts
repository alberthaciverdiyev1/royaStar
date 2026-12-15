import api from './client';
import type { ApiResponse, PaginatedResponse } from './types';

export interface PaymentStatus {
  has_setting: boolean;
  is_active: boolean;
  state: 'none' | 'disabled' | 'ok' | 'warning' | 'due' | 'overdue';
  restricted: boolean;
  days_left: number | null;
  overdue_days: number;
  overdue_periods: number;
  due_date: string | null;
  last_payment_date: string | null;
  period_days: number | null;
  period_unit: 'days' | 'months';
  amount: string;
  total_debt: string;
}

export interface PaymentSetting {
  id: number;
  user_id: number;
  is_active: boolean;
  period_days: number;
  period_unit: 'days' | 'months';
  amount: string;
  first_payment_date: string | null;
  next_payment_date: string | null;
  last_payment_date: string | null;
}

export interface PaymentUserRow {
  id: number;
  user: {
    id: number;
    name: string;
    surname: string | null;
    email: string;
    phone: string;
    avatar: string | null;
  } | null;
  setting: PaymentSetting;
  status: PaymentStatus;
  total_paid: string;
}

export interface PaymentStats {
  total_collected: string;
  month_collected: string;
  expected_total: string;
  overdue_total: string;
  upcoming_users: number;
  overdue_users: number;
  restricted_users: number;
}

export interface PaymentPeriod {
  id: number;
  due_date: string;
  amount: string;
  status: 'pending' | 'paid' | 'cancelled';
  is_overdue: boolean;
  paid_at: string | null;
  payment_id: number | null;
}

export interface PaymentRecord {
  id: number;
  amount: string;
  expected_amount: string;
  paid_at: string;
  method: string;
  status: 'confirmed' | 'cancelled';
  note: string | null;
  confirmed_by: string | null;
  cancelled_by: string | null;
  cancelled_at: string | null;
  cancel_reason: string | null;
  created_at: string;
  user?: {
    id: number;
    name: string;
    surname: string | null;
    email: string;
  } | null;
}

export interface PaymentUserDetail {
  user: {
    id: number;
    name: string;
    surname: string | null;
    email: string;
    phone: string;
  };
  setting: PaymentSetting | null;
  status: PaymentStatus;
  periods: PaymentPeriod[];
  payments: PaymentRecord[];
  total_paid: string;
}

export interface PaymentNotificationLog {
  id: number;
  type: string;
  title: string;
  body: string | null;
  status: 'pending' | 'sent' | 'failed' | 'skipped';
  is_manual: boolean;
  attempts: number;
  error: string | null;
  sent_at: string | null;
  created_at: string | null;
  period: { id: number; due_date: string; amount: string } | null;
  user: { id: number; name: string; surname: string | null; email: string } | null;
}

export interface PaymentNotificationSettings {
  payment_notifications_enabled: boolean;
  payment_notification_time: string;
  payment_notify_5_days: boolean;
  payment_notify_3_days: boolean;
  payment_notify_1_day: boolean;
  payment_notify_due: boolean;
}

export interface PaymentSettingInput {
  is_active: boolean;
  period_days: number;
  period_unit?: 'days' | 'months';
  amount: number;
  first_payment_date?: string | null;
  next_payment_date?: string | null;
}

export interface PaymentUnconfiguredUser {
  id: number;
  name: string;
  surname: string | null;
  email: string;
  phone: string;
}

export const paymentsApi = {
  stats: () =>
    api.get<ApiResponse<PaymentStats>>('/admin/payments/stats').then((r) => r.data),

  users: (params?: {
    page?: number;
    per_page?: number;
    search?: string;
    status?: string;
    from?: string;
    to?: string;
    sort?: string;
    direction?: string;
  }) => api.get<PaginatedResponse<PaymentUserRow>>('/admin/payments', { params }),

  unconfiguredUsers: (params?: { search?: string; per_page?: number }) =>
    api.get<PaginatedResponse<PaymentUnconfiguredUser>>('/admin/payments/unconfigured-users', { params }),

  userDetail: (userId: number) =>
    api.get<ApiResponse<PaymentUserDetail>>(`/admin/payments/${userId}`).then((r) => r.data),

  confirm: (
    userId: number,
    payload: {
      amount: number;
      paid_at: string;
      method: 'cash';
      note?: string | null;
      idempotency_key: string;
    },
  ) => api.post<ApiResponse<PaymentRecord>>(`/admin/payments/${userId}/confirm`, payload),

  cancel: (paymentId: number, reason: string) =>
    api.post<ApiResponse<PaymentRecord>>(`/admin/payments/${paymentId}/cancel`, { reason }),

  sendReminder: (userId: number) =>
    api.post<ApiResponse<PaymentNotificationLog>>(`/admin/payments/${userId}/remind`),

  history: (params?: {
    page?: number;
    per_page?: number;
    search?: string;
    status?: string;
    from?: string;
    to?: string;
  }) => api.get<PaginatedResponse<PaymentRecord>>('/admin/payments/history', { params }),

  notifications: (params?: {
    page?: number;
    per_page?: number;
    search?: string;
    status?: string;
    type?: string;
    from?: string;
    to?: string;
  }) => api.get<PaginatedResponse<PaymentNotificationLog>>('/admin/payments/notifications', { params }),

  notificationSettings: () =>
    api.get<ApiResponse<PaymentNotificationSettings>>('/admin/payments/notification-settings').then((r) => r.data),

  updateNotificationSettings: (payload: PaymentNotificationSettings) =>
    api.put<ApiResponse<PaymentNotificationSettings>>('/admin/payments/notification-settings', payload),

  updateSetting: (userId: number, payload: PaymentSettingInput) =>
    api.put<ApiResponse<{ setting: PaymentSetting; status: PaymentStatus }>>(
      `/admin/payments/${userId}/settings`,
      payload,
    ),
};
