import express from "express";
import fetch from "node-fetch";
import cors from "cors";
import dotenv from "dotenv";

dotenv.config();

const app = express();
app.use(cors());
app.use(express.json({ limit: "2mb" }));

app.post("/api/chat", async (req, res) => {
  try {
    const apiKey = process.env.OPENROUTER_API_KEY;
    if (!apiKey) {
      return res.status(500).json({ error: "OPENROUTER_API_KEY missing in .env" });
    }

    const body     = req.body || {};
    const model    = body.model       || "openai/gpt-oss-120b:free";
    const maxTok   = body.max_tokens  || 300;
    const temp     = body.temperature ?? 0.2;
    const system   = body.system      || "";
    const incoming = Array.isArray(body.messages) ? body.messages : [];

    if (!incoming.length) {
      return res.status(400).json({ error: "messages array is required" });
    }

    const messages = [
      ...(system ? [{ role: "system", content: system }] : []),
      ...incoming,
    ];

    const upstream = await fetch("https://openrouter.ai/api/v1/chat/completions", {
      method: "POST",
      headers: {
        "Authorization": `Bearer ${apiKey}`,
        "Content-Type":  "application/json",
        "HTTP-Referer":  process.env.SITE_URL  || "http://localhost:3000",
        "X-Title":       process.env.SITE_NAME || "ParkMate AI",
      },
      body: JSON.stringify({ model, max_tokens: maxTok, temperature: temp, messages }),
    });

    const data = await upstream.json().catch(() => ({}));

    if (!upstream.ok) {
      console.error("OpenRouter error:", data);
      return res.status(upstream.status).json({ error: data?.error?.message || "API error" });
    }

    res.json({ content: data.choices[0].message.content });

  } catch (err) {
    console.error("Server error:", err);
    res.status(500).json({ error: err.message });
  }
});

app.listen(3000, () => {
  console.log("Server running on http://localhost:3000");
});