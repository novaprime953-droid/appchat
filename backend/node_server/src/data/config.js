const toInt = (value, fallback) => {
  const parsed = Number.parseInt(value, 10);
  return Number.isFinite(parsed) ? parsed : fallback;
};

const allowedOrigins = (process.env.SOCKET_ALLOWED_ORIGINS || '*')
  .split(',')
  .map((origin) => origin.trim())
  .filter(Boolean);

export default {
  PORT: toInt(process.env.PORT || process.env.SOCKET_PORT, 65535),
  IP: process.env.SOCKET_BIND_IP || '127.0.0.1',
  HOST: process.env.REDIS_HOST || '127.0.0.1',
  URI: process.env.PHP_API_URL || 'https://your-domain.com',
  TOKEN: process.env.SOCKET_SHARED_TOKEN || 'CHANGE_ME_SOCKET_SHARED_TOKEN',
  API_KEY: process.env.API_KEY || 'CHANGE_ME_APPCHAT_API_KEY',
  REDIS_PORT: toInt(process.env.REDIS_PORT, 6379),
  REDIS_PW: process.env.REDIS_PASSWORD || '',
  ALLOWED_ORIGINS: allowedOrigins,
};
