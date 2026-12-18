(function (global) {
  const port = global.location.port;
  const isStaticServer = global.location.protocol === 'file:' || port === '5500' || port === '5501';
  global.AppConfig = {
    API_BASE_URL: global.AMCK_API_BASE || (isStaticServer ? 'http://localhost/AMCK-Compound/backend/api' : '../backend/api')
  };
})(globalThis);
