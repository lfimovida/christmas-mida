// axios-config.js
import axios from 'axios';

const url = 'http://localhost:3000'

export const axiosClient = axios.create({
  baseURL: url,
  headers: {
    'Content-Type': 'application/json',
    'Accept': 'application/json'
  }
});