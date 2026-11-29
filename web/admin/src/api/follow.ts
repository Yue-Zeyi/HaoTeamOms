import axios from 'axios';

export interface FollowStats {
  current: number;
  deferred: number;
  overdue: number;
  unassigned: number;
  completed: number;
  unconfigured: number;
}

export interface FollowTask {
  id: number;
  instance_id: number;
  order_id: number;
  order_no: string;
  node_key: string;
  node_title: string;
  node_type: string;
  status: number;
  runStatusText: string;
  bucket: string;
  assignee_id?: number | null;
  assignee_name?: string;
  due_at?: string | null;
  next_at?: string | null;
  completed_at?: string | null;
  receiver_name?: string;
  receiver_phone?: string;
  receiver_phone_masked?: string;
  product_title?: string;
  product_id?: number;
  admin_note?: string;
  order_status?: number;
  orderStatusText?: string;
  flow_id?: number;
  flow_name?: string;
  flow_type?: string;
  created_at?: string;
  order_created_at?: string;
  result?: Record<string, any>;
}

export interface FollowStep {
  key: string;
  title: string;
  type: string;
  state: string;
  runStatus?: number | null;
  runStatusText?: string;
  due_at?: string;
  next_at?: string;
  result?: Record<string, any>;
}

export interface FollowFlowInstance {
  id: number;
  flow_id: number;
  flow_name: string;
  flow_type: string;
  flow_version: number;
  status: number;
  statusText: string;
  current_node_key: string;
  current_node_title: string;
  current_run: Record<string, any> | null;
  current_node: Record<string, any> | null;
  steps: FollowStep[];
}

export interface FollowDetail {
  order: Record<string, any>;
  flows: FollowFlowInstance[];
  logs: Array<{
    id: number;
    action_type: string;
    operator_name: string;
    content: Record<string, any> | null;
    created_at: string;
    node_key: string;
  }>;
}

export function getFollowStats(params: Record<string, any> = {}) {
  return axios.get<FollowStats>('/admin/follow/stats', { params });
}

export function getFollowTasks(params: Record<string, any>) {
  return axios.get<{ list: FollowTask[]; total: number; page: number; pageSize: number }>(
    '/admin/follow/tasks',
    { params }
  );
}

export function getFollowDetail(orderId: number) {
  return axios.get<FollowDetail>('/admin/follow/detail', { params: { order_id: orderId } });
}

export function claimFollowTask(runId: number) {
  return axios.post('/admin/follow/claim', { run_id: runId });
}

export function completeFollowTask(runId: number, result: Record<string, any>) {
  return axios.post('/admin/follow/complete', { run_id: runId, result });
}

export function forceFollowTask(runId: number, reason: string) {
  return axios.post('/admin/follow/force', { run_id: runId, reason });
}

export function skipFollowTask(runId: number, reason: string) {
  return axios.post('/admin/follow/skip', { run_id: runId, reason });
}

export function deferFollowTask(runId: number, nextAt: string, reason = '') {
  return axios.post('/admin/follow/defer', { run_id: runId, next_at: nextAt, reason });
}

export function reassignFollowTask(runId: number, adminId: number) {
  return axios.post('/admin/follow/reassign', { run_id: runId, admin_id: adminId });
}

export function getUnconfiguredOrders(params: Record<string, any> = {}) {
  return axios.get<{ list: FollowTask[]; total: number; page: number; pageSize: number }>(
    '/admin/follow/unconfigured',
    { params }
  );
}

export function startFollow(orderId: number, flowId?: number) {
  return axios.post('/admin/follow/start', { order_id: orderId, flow_id: flowId });
}

export interface FollowFlowRow {
  id: number;
  code?: string | null;
  name: string;
  flow_type: string;
  description?: string;
  status: number;
  statusText?: string;
  current_version: number;
  product_count?: number;
  definition?: Record<string, any>;
  versions?: Array<Record<string, any>>;
  created_at?: string;
  updated_at?: string;
}

export interface FollowFlowOption {
  id: number;
  name: string;
  flow_type: string;
  current_version: number;
}

export function getFollowFlows(params: Record<string, any> = {}) {
  return axios.get<{ list: FollowFlowRow[] }>('/admin/follow/flowList', { params });
}

export function getFollowFlowDetail(id: number) {
  return axios.get<FollowFlowRow>('/admin/follow/flowDetail', { params: { id } });
}

export function getFollowFlowOptions() {
  return axios.get<{ list: FollowFlowOption[] }>('/admin/follow/flowOptions');
}

export function saveFollowFlow(data: Record<string, any>) {
  return axios.post<{ id: number }>('/admin/follow/flowSave', data);
}

export function validateFollowFlow(definition: Record<string, any>) {
  return axios.post<{ errors: string[]; ok: boolean }>('/admin/follow/flowValidate', { definition });
}

export function publishFollowFlow(id: number, note = '') {
  return axios.post('/admin/follow/flowPublish', { id, note });
}

export function archiveFollowFlow(id: number) {
  return axios.post('/admin/follow/flowArchive', { id });
}


export interface FollowNodeRow {
  id: number;
  title: string;
  node_type: string;
  description?: string;
  assignee_type: string;
  assignee_id?: number | null;
  sla_minutes: number;
  allow_skip: number;
  actions?: Array<Record<string, any>> | null;
  fields?: Array<Record<string, any>> | null;
  wait?: Record<string, any> | null;
  auto?: Record<string, any> | null;
  status: number;
  typeLabel?: string;
  created_at?: string;
  updated_at?: string;
}

export function getFollowNodes(params: Record<string, any> = {}) {
  return axios.get<{ list: FollowNodeRow[] }>('/admin/follow/nodeList', { params });
}

export function getFollowNodeOptions() {
  return axios.get<{ list: FollowNodeRow[] }>('/admin/follow/nodeOptions');
}

export function getFollowNodeDetail(id: number) {
  return axios.get<FollowNodeRow>('/admin/follow/nodeDetail', { params: { id } });
}

export function saveFollowNode(data: Record<string, any>) {
  return axios.post<{ id: number }>('/admin/follow/nodeSave', data);
}

export function deleteFollowNode(id: number) {
  return axios.post('/admin/follow/nodeDelete', { id });
}
