# Self-Hosting Ollama on Dokploy (Zero Data Retention)

This guide provides the complete setup for running **Ollama** alongside the **Mindful AU** backend on [Dokploy](https://dokploy.com/).

This setup guarantees **100% student data privacy and zero data retention**:
- Conversations are processed locally on your server.
- No text is sent to Google, OpenAI, OpenRouter, or any third-party cloud.
- Ollama is placed on the private Docker network (`aucms`) and is not exposed to the public internet.

---

## 1. Architecture

```
Internet ──▶ Traefik Reverse Proxy (SSL)
                   │
         ┌─────────┴─────────┐
         ▼                   ▼
    Frontend (React)    Backend (Laravel API)
    Port 80 (Public)     Port 80 (Public)
                             │
            Internal Network │ (Zero external access)
                             ▼
                        Ollama Service
                        http://ollama:11434/v1
```

---

## 2. Docker Compose Configuration

The backend `docker-compose.yml` already includes the `ollama` service:

```yaml
  ollama:
    image: ollama/ollama:latest
    restart: unless-stopped
    volumes:
      - ollama_models:/root/.ollama
    networks:
      - aucms
```

If your Dokploy host has an NVIDIA GPU, enable GPU passthrough by uncommenting:

```yaml
    deploy:
      resources:
        reservations:
          devices:
            - driver: nvidia
              count: all
              capabilities: [gpu]
```

---

## 3. Dokploy Environment Variables

In Dokploy, set the following environment variables on the `backend` service:

| Variable | Value | Purpose |
| :--- | :--- | :--- |
| `OPENROUTER_BASE_URL` | `http://ollama:11434/v1` | Points to the internal Ollama container |
| `OPENROUTER_API_KEY` | `ollama` | Dummy key for client compatibility |
| `OPENROUTER_CHAT_MODEL` | `llama3.1:8b` | The model pulled in Ollama |

---

## 4. Pulling the Model into Ollama

Once your Dokploy compose stack is deployed and running, pull the model once via terminal:

### From Dokploy Web Terminal:
Open the terminal on the `ollama` container and run:
```bash
ollama pull llama3.1:8b
```

### Or from your server SSH:
```bash
docker exec -it $(docker ps -qf "name=ollama") ollama pull llama3.1:8b
```

### Recommended Models:
* **`llama3.1:8b` (Default, Recommended):** Excellent empathy, fast response (<1s on GPU, 2-3s on 8-core CPU), requires ~6GB RAM.
* **`mistral:7b`:** High speed and low resource usage.
* **`llama3.3:70b`:** Counseling-grade depth for high-end servers with 48GB+ VRAM.

---

## 5. Verifying Zero External Leakage

1. Test an AI wellness chat message from the student portal.
2. In the Laravel response, check:
   - `provider_mode`: `external`
   - `provider_name`: `openrouter` (acting as local OpenAI-compatible client)
3. Check Ollama container logs:
   ```bash
   docker logs -f $(docker ps -qf "name=ollama")
   ```
   You will see the request streaming directly from the Laravel container `http://ollama:11434/v1/chat/completions`.
