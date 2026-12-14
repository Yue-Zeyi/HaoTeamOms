import axios from 'axios';

export interface SavedViewRow {
  id: number;
  module: string;
  name: string;
  query: Record<string, any>;
  is_default: number;
  sort: number;
}

export function getSavedViews(module: string) {
  return axios.get<{ list: SavedViewRow[] }>('/admin/saved-view/list', { params: { module } });
}

export function saveSavedView(data: {
  id?: number;
  module: string;
  name: string;
  query: Record<string, any>;
  is_default?: number;
}) {
  return axios.post<{ id: number }>('/admin/saved-view/save', data);
}

export function deleteSavedView(id: number) {
  return axios.post('/admin/saved-view/delete', { id });
}

export function setDefaultSavedView(id: number) {
  return axios.post('/admin/saved-view/setDefault', { id });
}
