FROM node:20-alpine
WORKDIR /app
COPY package.json package-lock.json* ./
RUN npm install --omit=dev --no-audit --no-fund
COPY . .
ENV NODE_ENV=production PORT=3000 DATA_DIR=/data ASSETS_DIR=/assets
USER node
EXPOSE 3000
CMD ["node", "server.js"]
