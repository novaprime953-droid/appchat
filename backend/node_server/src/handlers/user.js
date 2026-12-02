import { EventEmitter } from 'events';
import config from '../data/config.js';

export default class UserHandler extends EventEmitter {
    constructor(io,socket, redis, token) {
        super();
        this.io = io;
        this.socket = socket;
        this.redis = redis;
        this.token = token;
        this.userId = null;
        this.fullUserData = null;
        this.roomNum = null;
        this.rooms = new Set();
        this.initializeUser();
    }

    initializeUser() {
        this.socket.on('conn', this.userConn.bind(this));
        this.socket.on('joinRoom', this.joinRoom.bind(this));
        this.socket.on('leaveRoom', this.leaveRoom.bind(this));
        this.socket.on('disconnect', this.onDisconnect.bind(this));
    }

    async userConn(data = {}) {
        if (!data.apiKey || data.apiKey !== config.API_KEY) {
            this.socket.emit('loginFailed', { message: 'Invalid API key' });
            return;
        }
        if (!data.token) {
            this.socket.emit('loginFailed', { message: 'Token is required' });
            return;
        }
        try {
            const userId = await this.redis.get(data.token);
            if (!userId) {
                this.socket.emit('loginFailed', { message: 'Invalid token' });
                return;
            }

            this.socket.uid = userId;
            this.socket.token = data.token;
            this.token = data.token;
            this.userId = userId;
            this.fullUserData = data.user || data.fullUser || null;
            this.socket.join(`user:${userId}`);
            this.socket.join('app');
            await this.redis.sadd('app:online_users', userId);
            await this.redis.set('app:online_count', await this.redis.scard('app:online_users'));
            this.socket.emit('appCon', 1);
            if (this.fullUserData) {
                this.socket.emit('userData', this.fullUserData);
            }
            this.emit('loginSuccess', { userId, socketID: this.socket.id });

            if (data.rid) {
                await this.joinRoom({ rid: data.rid });
            }
        } catch (err) {
            console.log('Error during token validation:', err);
            this.socket.emit('loginFailed', { message: 'Internal server error' });
        }
    }

    async joinRoom(data = {}) {
        const rid = data.rid || data.room;
        if (!rid || !this.userId) return;
        this.roomNum = rid;
        this.rooms.add(String(rid));
        this.socket.join(`room:${rid}`);
        this.socket.join('room');
        await this.redis.sadd(`room:${rid}:online_users`, this.userId);
        const count = await this.redis.scard(`room:${rid}:online_users`);
        await this.redis.set(`room:${rid}:online_count`, count);
        await this.redis.set(`online:user:${this.userId}`, rid);
        data.user["users_count"] = count;
        this.io.to(`room:${rid}`).emit('enterRoom', data.user ?? {});
    }

    async leaveRoom(data = {}) {
        const rid = data.rid || this.roomNum;
        if (!rid || !this.userId) return;
        this.socket.leave(`room:${rid}`);
        this.socket.leave('room');
        this.rooms.delete(String(rid));
        await this.redis.srem(`room:${rid}:online_users`, this.userId);
        const count = await this.redis.scard(`room:${rid}:online_users`);
        await this.redis.set(`room:${rid}:online_count`, count);
        await this.redis.set('app:online_count', await this.redis.scard('app:online_users'));
        await this.redis.del(`online:user:${this.userId}`);
        this.roomNum = null;
    }

    async onDisconnect() {
        if (this.userId) {
            await this.redis.srem('app:online_users', this.userId);
            await this.redis.set('app:online_count', await this.redis.scard('app:online_users'));
            for (const rid of this.rooms) {
                const count = await this.redis.srem(`room:${rid}:online_users`, this.userId);
                await this.redis.set(`room:${rid}:online_count`, count);
            }
            await this.redis.del(`online:user:${this.userId}`);
            await this.redis.del(`private_chat:${this.userId}:active`);
        }
        console.log('User disconnected:', this.socket.id);
    }

}
