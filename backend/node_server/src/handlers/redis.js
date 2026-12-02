import { createClient } from 'redis';
import { EventEmitter } from 'events';

import config from '../data/config.js';

export default class RedisHandler extends EventEmitter {
    constructor() {
        super();

        this.con = false;
        const redisOptions = {
            socket: { host: config.HOST, port: config.REDIS_PORT },
        };
        if (config.REDIS_PW && config.REDIS_PW !== '') {
            redisOptions.password = config.REDIS_PW;
        }

        this.client = createClient(redisOptions);
        this.subscriber = createClient(redisOptions);

        this.connect();
    }

    async connect() {
        try {
            this.client.on('error', err => console.error('Redis Client Error', err));
            this.subscriber.on('error', err => console.error('Redis subscriber Error', err));
            await this.client.connect();
            await this.subscriber.connect();

            this.listenToChannel("update", (d) => {
                try {
                    const data = JSON.parse(d);
                    this.emit(data.channel, data);
                } catch (error) {
                    console.error("Invalid Redis JSON message", error);
                }
            });
            console.log(`redis connect Success`);
            this.con = true;
        } catch (err) {
            console.error('Error connecting to Redis:', err);
        }
    }

    async set(key, value) {
        try {
            await this.client.set(key, value);
            console.log(`Set key: ${key}, value: ${value}`);
        } catch (err) {
            console.error('Error in set:', err);
        }
    }

    async get(key) {
        try {
            const value = await this.client.get(key);
            console.log(`Get key: ${key}, value: ${value}`);
            return value;
        } catch (err) {
            console.error('Error in get:', err);
        }
    }

    async getJson(key) {
        const value = await this.get(key);
        if (!value) return null;
        try {
            return JSON.parse(value);
        } catch (err) {
            console.error('Error parsing JSON key:', key, err);
            return null;
        }
    }

    async del(key) {
        try {
            await this.client.del(key);
        } catch (err) {
            console.error('Error in del:', err);
        }
    }

    async hset(hash, key, value) {
        try {
            await this.client.hSet(hash, key, value);
            console.log(`Set hash: ${hash}, key: ${key}, value: ${value}`);
        } catch (err) {
            console.error('Error in hset:', err);
        }
    }

    async hget(hash, key) {
        try {
            const value = await this.client.hGet(hash, key);
            console.log(`Get hash: ${hash}, key: ${key}, value: ${value}`);
            return value;
        } catch (err) {
            console.error('Error in hget:', err);
        }
    }

    async sadd(key, value) {
        try {
            await this.client.sAdd(key, String(value));
            return await this.client.sCard(key);
        } catch (err) {
            console.error('Error in sadd:', err);
            return 0;
        }
    }

    async srem(key, value) {
        try {
            await this.client.sRem(key, String(value));
            return await this.client.sCard(key);
        } catch (err) {
            console.error('Error in srem:', err);
            return 0;
        }
    }

    async scard(key) {
        try {
            return await this.client.sCard(key);
        } catch (err) {
            console.error('Error in scard:', err);
            return 0;
        }
    }

    listenToChannel(channel, callback) {
        this.subscriber.subscribe(channel, (message) => {
            console.log(`Message received on channel "${channel}": ${message}`);
            if (callback) callback(message);
        });
    }

    async quit() {
        await this.client.quit();
        await this.subscriber.quit();
        console.log('Redis connections closed');
    }
}
