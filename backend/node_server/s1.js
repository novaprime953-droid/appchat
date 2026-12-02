import express from 'express';
import http from 'http';
import { Server } from 'socket.io';
import config from './src/data/config.js';
import UserHandler from './src/handlers/user.js';
import RedisHandler from './src/handlers/redis.js';

const app = express();
const server = http.createServer(app);
const io = new Server(server, {
    cors: { origin: config.ALLOWED_ORIGINS.includes('*') ? '*' : config.ALLOWED_ORIGINS, methods: ['GET', 'POST'] }
});

const PORT = config.PORT;
app.use(express.static('public'));

const allUsers = {};
const redis = new RedisHandler();

io.on('connection', async (socket) => {
    console.log(`New connection: ${socket.id}`);
    const user = new UserHandler(io, socket, redis, '');

    user.on('loginSuccess', (data) => {
        if (!data?.userId) return;
        allUsers[data.userId] = user;
        socket.uid = data.userId;
        console.log(`user ${data.userId} connected on ${data.socketID}`);
    });

    socket.on('disconnect', () => {
        console.log(`Client ${socket.id} uid=${socket.uid} disconnected`);
        user.removeAllListeners();
        if (socket.uid && allUsers[socket.uid]) {
            delete allUsers[socket.uid];
        }
    });
});

redis.on('user', async (d) => {
    const msg = d.msg || {};
    const id = d.id ?? 0;
    const rid = d.rid ?? 0;
    const event = d.event ?? 'message';

    if (event === 'forceLogout' && id > 0 && allUsers[id]?.socket) {
        allUsers[id].socket.emit('forceLogout', msg);
        allUsers[id].socket.disconnect(true);
        return;
    }

    if (event === 'enterRoom' && id > 0 && allUsers[id]?.socket) {
        if (rid) {
            await allUsers[id].joinRoom({ rid,'user' : msg });
        }
        return;
    }

    if (id > 0) {
        io.to(`user:${id}`).emit(event, msg);
    }
});

redis.on('room', (d) => {
    const msg = d.msg || {};
    const id = d.id ?? 0;
    const event = d.event ?? 'message';
    if (id > 0) {
        io.to(`room:${id}`).emit(event, msg);
    } else {
        io.to('room').emit(event, msg);
    }
});

redis.on('app', (d) => {
    io.to('app').emit(d.event ?? 'message', d.msg || {});
});

server.listen(PORT, () => {
    console.log(`Server running on ${config.IP}:${PORT}`);
});
