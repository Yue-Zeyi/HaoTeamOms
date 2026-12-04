const TOKEN_KEY = 'token';

const readToken = (): string => {
  try {
    const session = sessionStorage.getItem(TOKEN_KEY);
    if (session) return session;
  } catch {
    /* 隐私模式忽略 */
  }
  try {
    return localStorage.getItem(TOKEN_KEY) || '';
  } catch {
    return '';
  }
};

const isLogin = () => !!readToken();

const getToken = () => readToken();

/**
 * @param remember true = 关闭浏览器仍保留（localStorage）
 *                 false = 仅当前标签页（sessionStorage）
 */
const setToken = (token: string, remember = false) => {
  try {
    sessionStorage.removeItem(TOKEN_KEY);
  } catch {
    /* 忽略 */
  }
  try {
    localStorage.removeItem(TOKEN_KEY);
  } catch {
    /* 忽略 */
  }
  try {
    (remember ? localStorage : sessionStorage).setItem(TOKEN_KEY, token);
  } catch {
    /* 隐私模式忽略 */
  }
};

const clearToken = () => {
  try {
    sessionStorage.removeItem(TOKEN_KEY);
  } catch {
    /* 忽略 */
  }
  try {
    localStorage.removeItem(TOKEN_KEY);
  } catch {
    /* 忽略 */
  }
};

export { isLogin, getToken, setToken, clearToken };
