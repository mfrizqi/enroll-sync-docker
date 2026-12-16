import react from '@vitejs/plugin-react';
import { defineConfig } from 'vite';

// In Docker the API is reachable as http://api:8080 (set API_PROXY); locally it is on localhost.
export default defineConfig({
  plugins: [react()],
  server: {
    host: true,
    port: 5173,
    proxy: {
      '/api': {
        target: process.env.API_PROXY ?? 'http://localhost:8080',
        changeOrigin: true,
      },
    },
  },
});
