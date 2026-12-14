import axios from 'axios';

export interface QuickSearchItem {
  id: number;
  title: string;
  subtitle: string;
  url: string;
}

export interface QuickSearchGroup {
  type: string;
  label: string;
  items: QuickSearchItem[];
}

export function quickSearch(keyword: string) {
  return axios.get<{ groups: QuickSearchGroup[]; keyword: string }>('/admin/search/quick', {
    params: { keyword },
  });
}
