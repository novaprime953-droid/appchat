module.exports = {
  apps: [{
    name: 'appchat-socket',
    script: 's1.js',
    instances: 1,
    exec_mode: 'fork',
    env: {
      NODE_ENV: 'production',
      PORT: '65535'
    }
  }]
};