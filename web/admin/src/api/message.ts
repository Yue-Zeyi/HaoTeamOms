/**
 * 站内消息中心（脚手架组件依赖）
 * 本系统无站内信功能：类型与接口保留以通过类型检查，数据恒为空
 */
export interface MessageRecord {
  id: number;
  type: 'message' | 'notice' | string;
  title: string;
  subTitle?: string;
  avatar?: string;
  content?: string;
  time?: string;
  status?: number;
  messageType?: number;
}

export type MessageListType = MessageRecord[];

export function queryMessageList(): Promise<{ data: MessageListType }> {
  return Promise.resolve({ data: [] });
}

export function setMessageStatus(data: { ids: number[] }): Promise<{ data: true }> {
  return Promise.resolve({ data: true });
}
