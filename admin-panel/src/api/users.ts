import api from './client';
import type { ApiResponse, PaginatedResponse } from './types';

export interface UserStudentInfo {
  id: number;
  grade: number | null;
  school: string | null;
  city: string | null;
}

export interface User {
  id: number;
  name: string;
  surname: string | null;
  phone: string;
  email: string;
  avatar: string | null;
  type: string;
  is_approved: boolean;
  total_stars?: number;
  student?: UserStudentInfo | null;
  created_at: string;
  payment?: UserPaymentDetail | null;
}

export interface UserPaymentSetting {
  id: number;
  user_id: number;
  is_active: boolean;
  period_days: number;
  amount: string;
  first_payment_date: string | null;
  next_payment_date: string | null;
  last_payment_date: string | null;
}

export interface UserPaymentPeriod {
  id: number;
  due_date: string;
  amount: string;
  status: 'pending' | 'paid' | 'cancelled';
  is_overdue: boolean;
}

export interface UserPaymentRecord {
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
  created_at: string;
}

export interface UserPaymentDetail {
  setting: UserPaymentSetting | null;
  status: {
    has_setting: boolean;
    is_active: boolean;
    state: string;
    restricted: boolean;
    days_left: number | null;
    overdue_days: number;
    overdue_periods: number;
    due_date: string | null;
    amount: string;
    total_debt: string;
  };
  periods: UserPaymentPeriod[];
  payments: UserPaymentRecord[];
  total_paid: string;
}

export interface UserPayload {
  name: string;
  surname?: string | null;
  phone: string;
  email: string;
  password?: string;
  type: 'student' | 'admin';
  is_approved?: boolean;
  payment?: {
    is_active: boolean;
    period_days: number;
    amount: number;
    first_payment_date?: string | null;
    next_payment_date?: string | null;
  } | null;
}

export const usersApi = {
  list: (params?: { page?: number; per_page?: number; search?: string; status?: string }) =>
    api.get<PaginatedResponse<User>>('/admin/users', { params }),

  create: (payload: UserPayload) =>
    api.post<ApiResponse<User>>('/admin/users', payload),

  update: (id: number, payload: UserPayload) =>
    api.put<ApiResponse<User>>(`/admin/users/${id}`, payload),

  getDetails: (id: number) =>
    api.get<ApiResponse<User>>(`/admin/users/${id}`),

  pending: (params?: { page?: number; per_page?: number }) =>
    api.get<PaginatedResponse<User>>('/admin/users/pending', { params }),

  approve: (id: number) =>
    api.post(`/admin/users/${id}/approve`),

  changePassword: (id: number, password: string) =>
    api.post(`/admin/users/${id}/password`, { password }),
};
