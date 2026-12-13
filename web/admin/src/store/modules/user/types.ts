export interface UserState {
  /** 超级管理员：绕过所有权限校验 */
  isSuper?: boolean;
  /** 权限点列表，如 ['order.view', 'order.refund'] */
  permissions?: string[];
  /** 企微客户联系能力是否可用（客户管理菜单的开关） */
  wecomCustomerEnabled?: boolean;
  name?: string;
  avatar?: string;
  job?: string;
  organization?: string;
  location?: string;
  email?: string;
  introduction?: string;
  personalWebsite?: string;
  jobName?: string;
  organizationName?: string;
  locationName?: string;
  phone?: string;
  registrationDate?: string;
  accountId?: string;
  certification?: number;
  infoLoaded: boolean;
}
